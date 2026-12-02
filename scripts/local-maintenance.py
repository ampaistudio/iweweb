"""Dependency release worker for local development and a private hosting cron."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from contextlib import ExitStack, contextmanager
from functools import partial
import fcntl
import hashlib
from html.parser import HTMLParser
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import tempfile
import threading
import time
from urllib.error import HTTPError
from urllib.parse import quote, urljoin, urlsplit
from urllib.request import Request, urlopen
from xml.etree import ElementTree

ROOT = Path(__file__).resolve().parents[1]
APPS = (Path('.'), Path('admin-panel'))
MANIFESTS = ('package.json', 'package-lock.json')
VERSION = re.compile(r'(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)')
DAY = 86400


def inputs():
    for app in APPS:
        for name in (*MANIFESTS, 'index.html', 'tsconfig.json', 'vite.config.ts', 'public', 'src'):
            path = ROOT / app / name
            if path.is_dir():
                yield from sorted(p for p in path.rglob('*') if p.is_file())
            elif path.is_file():
                yield path
    yield ROOT / 'scripts/check-hardcoding.mjs'


def snapshot(target=None):
    digest = hashlib.sha256()
    for path in inputs():
        relative = path.relative_to(ROOT)
        data = path.read_bytes()
        digest.update(relative.as_posix().encode() + b'\0' + hashlib.sha256(data).digest())
        if target:
            dest = target / relative
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(data)
    return digest.hexdigest()


def read(path):
    return json.loads(path.read_text())


def direct(app):
    manifest = read(app / 'package.json')
    packages = read(app / 'package-lock.json')['packages']
    names = manifest.get('dependencies', {}) | manifest.get('devDependencies', {})
    return {n: packages['node_modules/' + n]['version'] for n in names}


def releases(name):
    url = 'https://registry.npmjs.org/' + quote(name, safe='')
    with urlopen(Request(url, headers={'Accept': 'application/vnd.npm.install-v1+json'}), timeout=25) as response:
        doc = json.load(response)
    latest = doc['dist-tags']['latest']
    return latest, [v for v, meta in doc['versions'].items() if not meta.get('deprecated')]


def parts(value):
    match = VERSION.fullmatch(value)
    return tuple(map(int, match.groups())) if match else None


def next_version(current, latest, available):
    base, ceiling = parts(current), parts(latest)
    if not base or not ceiling or not base[0]:
        return None
    eligible = sorted(v for item in available if (v := parts(item))
                      and base < v <= ceiling and v[0] == base[0])
    if eligible:
        nearest = eligible[0][1]
        return '.'.join(map(str, max(v for v in eligible if v[1] == nearest)))
    return None


def family(name):
    if name.startswith('@tiptap/'):
        return 'tiptap'
    if name in ('react', 'react-dom', '@types/react', '@types/react-dom'):
        return 'react'
    if name in ('vite', '@vitejs/plugin-react', 'vite-plugin-singlefile', 'tailwindcss', '@tailwindcss/vite'):
        return 'vite-tailwind'
    return name


def audit(app):
    result = subprocess.run(['npm', 'audit', '--package-lock-only', '--json'], cwd=app,
                            capture_output=True, text=True, timeout=90)
    data = json.loads(result.stdout)
    if result.returncode not in (0, 1) or 'vulnerabilities' not in data or 'error' in data:
        raise ValueError('Registro de avisos de seguridad no disponible.')
    return {name for name, issue in data['vulnerabilities'].items()
            if issue['severity'] in ('high', 'critical')}


def choose(work, registry):
    groups = {}
    deferred = 0
    for app in APPS:
        for name, current in direct(work / app).items():
            latest, versions = registry[name]
            target = next_version(current, latest, versions)
            if target:
                groups.setdefault((app, family(name)), {})[name] = target
            elif current != latest:
                deferred += 1
    if not groups:
        return None, deferred
    advisories = {app: audit(work / app) for app in APPS}
    key = min(groups, key=lambda k: (-len(groups[k].keys() & advisories[k[0]]),
                                     len(groups[k]), str(k[0]), k[1]))
    return (key[0], groups[key]), deferred


class Preview(SimpleHTTPRequestHandler):
    def do_GET(self):
        path = urlsplit(self.path).path
        if not Path(path).suffix and not path.startswith('/api/'):
            self.path = '/index.html'
        super().do_GET()

    def log_message(self, *args):
        pass


@contextmanager
def preview(root):
    server = ThreadingHTTPServer(('127.0.0.1', 0), partial(Preview, directory=str(root)))
    thread = threading.Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        yield 'http://127.0.0.1:' + str(server.server_port)
    finally:
        server.shutdown()
        server.server_close()
        thread.join()


def run(args, cwd, env=None):
    print('>', *args, flush=True)
    subprocess.run(args, cwd=cwd, env=env, check=True, timeout=240, stdin=subprocess.DEVNULL)


def browser_checks(release):
    with ExitStack() as stack:
        web, panel = [(release / app / 'dist').resolve() for app in APPS]
        env = dict(os.environ)
        if env.get('IWE_TEST_INTERCEPT_BUILDS') == '1':
            env.update(IWE_TEST_WEB_URL='http://127.0.0.1:5173', IWE_TEST_WEB_BUILD=str(web),
                       IWE_TEST_PANEL_URL='http://127.0.0.1:5174', IWE_TEST_PANEL_BUILD=str(panel))
        else:
            env.update(IWE_TEST_WEB_URL=stack.enter_context(preview(web)),
                       IWE_TEST_PANEL_URL=stack.enter_context(preview(panel)))
        for script in ('test_site_recovery_browser.mjs', 'test_editorial_browser.mjs'):
            run(['node', 'tests/' + script], ROOT, env)


def prepare(work, release, app, changes, fingerprint, report):
    if app is not None:
        update_dependencies(work / app, changes)
    for a in APPS:
        directory = work / a
        name = 'web' if a == APPS[0] else 'panel'
        report(f'Instalando y auditando dependencias de {name}…', phase='installing')
        run(['npm', 'ci', '--strict-peer-deps', '--ignore-scripts', '--no-audit'], directory)
        issues = audit(directory)
        if issues:
            raise ValueError('Avisos altos o críticos en la tanda de prueba (' + str(len(issues)) +
                             '): ' + ', '.join(sorted(issues)))
        report(f'Compilando {name}…', phase='building')
        run([str(directory / 'node_modules/.bin/tsc'), '--noEmit'], directory)
        run(['npm', 'run', 'build'], directory)
        dest = release / a
        dest.mkdir(parents=True, exist_ok=True)
        shutil.copytree(directory / 'dist', dest / 'dist')
        for name in MANIFESTS:
            shutil.copy2(directory / name, dest / name)
    (release / 'source').write_text(fingerprint)
    report('Probando la web y el panel en el navegador…', phase='testing')
    browser_checks(release)


def update_dependencies(directory, changes):
    before = direct(directory)
    manifest = read(directory / 'package.json')
    for name, target in changes.items():
        section = 'dependencies' if name in manifest['dependencies'] else 'devDependencies'
        manifest[section][name] = target
    (directory / 'package.json').write_text(json.dumps(manifest, indent=2) + '\n')
    if any(family(name) == 'tiptap' for name in changes):
        # TipTap packages require exact versions of their peers. Resolve the whole
        # family together so npm cannot reuse peers from the previous version.
        lock_path = directory / 'package-lock.json'
        lock = read(lock_path)
        lock['packages'] = {
            path: package for path, package in lock['packages'].items()
            if not path.rsplit('node_modules/', 1)[-1].startswith('@tiptap/')
        }
        lock_path.write_text(json.dumps(lock, indent=2) + '\n')
    run(['npm', 'install', '--package-lock-only', '--strict-peer-deps', '--ignore-scripts', '--no-audit'], directory)
    if direct(directory) != before | changes:
        raise ValueError('El resolvedor cambió dependencias directas fuera de la tanda.')


def stamp(release, site):
    baseline = read(site / 'api/storage/release.json')
    files = sorted(p for p in release.rglob('*') if p.is_file())
    manifest = {
        'id': release.name,
        'base_release': baseline.get('id') or baseline.get('commit'),
        'source_sha256': (release / 'source').read_text(),
        'node_version': subprocess.check_output(
            ['node', '-p', 'process.versions.node'], text=True, timeout=10).strip(),
        'migrations': baseline.get('migrations', []),
        'files': {p.relative_to(release).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest()
                  for p in files},
    }
    (release / 'release.json').write_text(json.dumps(manifest, indent=2) + '\n')


class PanelScripts(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.sources = []
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == 'script' and attributes.get('src', '').startswith('./assets/'):
            self.sources.append(attributes['src'])


def check_site(site, release, origin, panel_slug, expected):
    def fetch(path, release_header=None):
        request = Request(urljoin(origin + '/', path), headers={'Cache-Control': 'no-cache'})
        with urlopen(request, timeout=15) as response:
            if response.geturl() != request.full_url:
                raise ValueError('El dominio redirigió una comprobación de la versión.')
            if release_header is not None and response.headers.get('X-IWE-Release') != release_header:
                observed = response.headers.get('X-IWE-Release', 'sin encabezado')
                raise ValueError(f'{path} sirve {observed}; se esperaba {release_header}.')
            return response.read()

    web = release / 'dist' if release else site
    panel = (release or site) / 'admin-panel/dist'
    if fetch('/', expected) != (web / 'index.html').read_bytes():
        raise ValueError('La portada no coincide con el build validado.')
    panel_path = '/' + quote(panel_slug, safe='') + '/'
    served = PanelScripts(fetch(panel_path + 'login', expected).decode()).sources
    original = PanelScripts((panel / 'index.html').read_text()).sources
    if not original or served != original:
        raise ValueError('El panel no referencia el JavaScript validado.')
    for asset in original:
        # The same hashed asset can be served from a previous release's cache.
        if fetch(urljoin(panel_path, asset)) != (panel / asset).read_bytes():
            raise ValueError('El JavaScript del panel no coincide con el build validado.')
    def api(path):
        data = json.loads(fetch(path))
        if not data.get('success'):
            raise ValueError(f'Falló la API pública {path}.')
        return data['data']

    def menu_targets(items):
        for item in items:
            if item['link_type'] == 'activity':
                yield item['target_value']
            yield from menu_targets(item.get('children', []))

    wanted = set(menu_targets(api('/api/menu')))
    catalog = {item['id']: item for item in api('/api/activities')}
    sitemap = ElementTree.fromstring(fetch('/sitemap.xml'))
    paths = {urlsplit(loc.text).path for loc in sitemap.findall('.//{*}loc') if loc.text}
    if not wanted <= catalog.keys() or any('/tour/' + slug not in paths for slug in wanted):
        raise ValueError('Hay destinos del menú que faltan en el catálogo o sitemap.')
    detail_id, checked_media = None, False
    for item in catalog.values():
        media = item.get('image_url') or item.get('image') or ''
        media_url = urlsplit(urljoin(origin + '/', media))
        if media_url.netloc == urlsplit(origin).netloc and media_url.path.startswith('/api/uploads/'):
            detail_id, checked_media = item['id'], bool(fetch(media_url.path))
            if not checked_media:
                raise ValueError('El medio del CMS no tiene contenido.')
            break
    if detail_id is None and catalog:
        detail_id = next(iter(catalog))
    if detail_id:
        escaped_id = quote(detail_id, safe='')
        if api('/api/activities/' + escaped_id)['id'] != detail_id or fetch('/tour/' + escaped_id, expected) != (web / 'index.html').read_bytes():
            raise ValueError('Falló la ficha pública de actividad.')
    try:
        fetch('/api/health/release')
    except HTTPError as error:
        if error.code != 401:
            raise
    else:
        raise ValueError('El diagnóstico de versión respondió sin autenticación.')
    return {'menu_destinations': len(wanted), 'catalog_items': len(catalog),
            'detail': detail_id, 'media_checked': checked_media, 'protected_diagnostic': 401}


def record(directory, result, **details):
    with (directory / 'runs.jsonl').open('a', encoding='utf-8') as log:
        log.write(json.dumps({'time': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
                              'result': result, **details}, ensure_ascii=False) + '\n')


def switch(link, target):
    temp = link.with_suffix('.next')
    temp.unlink(missing_ok=True)
    temp.symlink_to(target, target_is_directory=True)
    os.replace(temp, link)


def recover(directory):
    journal = directory / 'rollback.json'
    if journal.exists():
        previous = read(journal)
        if previous:
            switch(directory / 'active', previous)
        else:
            (directory / 'active').unlink(missing_ok=True)
        journal.unlink()


def journal(directory, filename, value):
    temp = directory / (filename + '.tmp')
    temp.write_text(json.dumps(value))
    os.replace(temp, directory / filename)


def rollback(directory, site, origin, panel_slug):
    link = directory / 'active'
    current = link.resolve(strict=True)
    previous = read(directory / 'last-good.json')
    if previous['active'] != current.name:
        raise ValueError('El registro de reversión no corresponde a la versión activa.')
    name = previous['previous']
    target = None if name == 'baseline' else (directory / name).resolve(strict=True)
    if target and (target.parent != directory or not target.name.startswith('release-')):
        raise ValueError('El destino de reversión no pertenece al directorio de mantenimiento.')
    journal(directory, 'rollback.json', str(current))
    try:
        if target is None:
            link.unlink()
        else:
            switch(link, target)
        checks = check_site(site, target, origin, panel_slug, name)
        record(directory, 'rolled_back', before=current.name, after=name, checks=checks)
        (directory / 'rollback.json').unlink()
    except BaseException:
        recover(directory)
        raise


def cycle(directory, report, production=None, verify_activation=False):
    link = directory / 'active'
    registry = {}
    applied = 0
    batches = 0
    if production:
        site, origin, panel_slug = production
    for _ in range(64):
        with tempfile.TemporaryDirectory(dir=directory) as temp:
            work = Path(temp)
            fingerprint = snapshot(work)
            if link.exists():
                if (link / 'source').read_text() != fingerprint:
                    raise ValueError('La copia de trabajo cambió desde la última versión de mantenimiento.')
                for app in APPS:
                    for name in MANIFESTS:
                        shutil.copy2(link / app / name, work / app / name)
            if verify_activation:
                batch, deferred = (None, {}), 0
            elif not registry:
                names = sorted(set().union(*(direct(work / a) for a in APPS)))
                with ThreadPoolExecutor(max_workers=4) as pool:
                    registry = dict(zip(names, pool.map(releases, names)))
            if not verify_activation:
                batch, deferred = choose(work, registry)
            if not batch:
                remaining = set().union(*(audit(work / a) for a in APPS))
                if remaining:
                    raise ValueError('Quedan avisos altos o críticos: ' + ', '.join(sorted(remaining)))
                message = f'Ciclo completo. Cambios fuera de la política automática: {deferred}.'
                report(message, phase='completed', deferred=deferred)
                return message
            app, changes = batch
            report('Verificando activación y reversión.' if verify_activation else
                   'Probando ' + ('web' if app == APPS[0] else 'dashboard') + ' · ' +
                   ', '.join(n + ' ' + v for n, v in changes.items()), phase='checking')
            release = Path(tempfile.mkdtemp(prefix='release-', dir=directory))
            try:
                prepare(work, release, app, changes, fingerprint, report)
                if snapshot() != fingerprint:
                    raise ValueError('Las fuentes cambiaron durante las pruebas.')
                previous = str(link.resolve()) if link.exists() else None
                before = Path(previous).name if previous else 'baseline'
                if production:
                    check_site(site, Path(previous) if previous else None, origin, panel_slug, before)
                    stamp(release, site)
                    record(directory, 'validated', before=before, candidate=release.name)
                journal(directory, 'rollback.json', previous)
                report('Activando el candidato y verificando el sitio…', phase='publishing')
                switch(link, release)
                browser_checks(link)
                if production:
                    checks = check_site(site, release, origin, panel_slug, release.name)
                    record(directory, 'activated', before=before, after=release.name, checks=checks)
                if verify_activation:
                    recover(directory)
                    checks = check_site(site, Path(previous) if previous else None, origin, panel_slug, before)
                    record(directory, 'rolled_back', before=release.name, after=before, checks=checks)
                    message = f'Prueba completada. Versión activa: {before}.'
                    report(message, phase='verified')
                    return message
                if production:
                    journal(directory, 'last-good.json', {'active': release.name, 'previous': before})
                (directory / 'rollback.json').unlink()
            except BaseException:
                recover(directory)
                if production:
                    restored = link.resolve() if link.exists() else None
                    name = restored.name if restored else 'baseline'
                    try:
                        check_site(site, restored, origin, panel_slug, name)
                    except Exception as verification_error:
                        record(directory, 'rollback_check_failed', active=name, message=str(verification_error))
                    else:
                        record(directory, 'active_after_failure', active=name)
                shutil.rmtree(release)
                raise
            applied += len(changes)
            batches += 1
            report('Tanda aplicada. Revisando las actualizaciones restantes…',
                   phase='checking', applied=applied, batches=batches)
            for path in directory.glob('release-*'):
                if path != release and str(path) != previous:
                    shutil.rmtree(path)
    message = 'Límite del ciclo alcanzado. El próximo ciclo recalculará los pendientes.'
    report(message, phase='partial')
    return message


def initialize_control(db):
    db.execute('''CREATE TABLE IF NOT EXISTS control(
        id INTEGER PRIMARY KEY, automatic INTEGER, requested INTEGER, running INTEGER,
        heartbeat INTEGER, last_run INTEGER, message TEXT, progress TEXT)''')
    if 'progress' not in {column[1] for column in db.execute('PRAGMA table_info(control)')}:
        db.execute('ALTER TABLE control ADD COLUMN progress TEXT')
    db.execute("""INSERT OR IGNORE INTO control
        (id,automatic,requested,running,heartbeat,last_run,message)
        VALUES(1,0,0,0,0,0,'Listo para actualizar.')""")
    interrupted = db.execute('SELECT progress,last_run,heartbeat FROM control WHERE id=1 AND running=1').fetchone()
    if interrupted:
        raw, started, heartbeat = interrupted
        progress = json.loads(raw) if raw else {}
        progress.update(phase='interrupted', finishedAt=max(started, heartbeat))
        db.execute("""UPDATE control SET running=0,progress=?,
            message='Ciclo interrumpido. Se conservó la última versión validada.' WHERE id=1""",
            (json.dumps(progress),))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--once', action='store_true')
    parser.add_argument('--site-root', type=Path, help='Raíz pública del sitio configurado para producción.')
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument('--scheduled', action='store_true', help='Atiende la cola y el plazo automático desde cron.')
    modes.add_argument('--verify-activation', action='store_true', help='Valida, activa, comprueba y revierte un candidato.')
    modes.add_argument('--rollback', action='store_true', help='Restaura los builds previos de producción.')
    args = parser.parse_args()
    if bool(args.site_root) != (args.scheduled or args.verify_activation or args.rollback) or (args.site_root and args.once):
        parser.error('Usá --site-root con --scheduled, --verify-activation o --rollback.')
    os.umask(0o077)
    production = None
    site = args.site_root.resolve() if args.site_root else ROOT
    php = os.environ.get('IWE_PHP_CLI', 'php')
    php_setup = ('require "api/core/health/LocalMaintenance.php"; '
                 '$config = require "api/config/config.php"; '
                 'echo json_encode([LocalMaintenance::directory(), LocalMaintenance::productionEnabled($config), '
                 '$config["app"]["site_url"], $config["app"]["panel_slug"]]);')
    raw = subprocess.check_output([php, '-r', php_setup], cwd=site)
    folder, enabled, origin, panel_slug = json.loads(raw)
    directory = Path(folder)
    if args.site_root:
        if not enabled or urlsplit(origin).scheme != 'https' or not panel_slug or ROOT.is_relative_to(site):
            parser.error('Producción requiere HTTPS, panel configurado y fuentes privadas fuera del sitio.')
        production = (site, origin.rstrip('/'), panel_slug)
    with (directory / 'worker.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print('Ya hay un ciclo en ejecución.', flush=True)
            return 0
        recover(directory)
        if args.rollback:
            rollback(directory, *production)
            print('Versión anterior verificada en el dominio.', flush=True)
            return 0
        db = sqlite3.connect(directory / 'state.sqlite', isolation_level=None)
        initialize_control(db)

        def report(message, **update):
            progress.update(update)
            db.execute('UPDATE control SET message=?,progress=? WHERE id=1', (message, json.dumps(progress)))
        def heartbeat():
            with sqlite3.connect(directory / 'state.sqlite', isolation_level=None) as pulse:
                while True:
                    pulse.execute('UPDATE control SET heartbeat=?', (int(time.time()),))
                    time.sleep(10)
        threading.Thread(target=heartbeat, daemon=True).start()
        while True:
            now = int(time.time())
            db.execute('UPDATE control SET heartbeat=? WHERE id=1', (now,))
            progress = {'phase': 'checking', 'applied': 0, 'batches': 0}
            claimed = db.execute("""UPDATE control SET requested=0,running=1,last_run=?,progress=?,message='Evaluando versiones…'
                WHERE id=1 AND (requested=1 OR ? OR (automatic=1 AND last_run<=?))""",
                (now, json.dumps(progress), args.once or args.verify_activation, now-DAY)).rowcount
            if claimed:
                try:
                    message = cycle(directory, report, production, args.verify_activation)
                    result = 0
                except Exception as exc:
                    print(exc, flush=True)
                    message = 'Ciclo detenido. ' + str(exc)[:200]
                    progress['phase'] = 'failed'
                    result = 1
                progress['finishedAt'] = int(time.time())
                db.execute('UPDATE control SET running=0,message=?,progress=? WHERE id=1',
                           (message, json.dumps(progress)))
                if production:
                    record(directory, 'completed' if result == 0 else 'failed', message=message)
                    print(message, flush=True)
                if args.once:
                    db.execute('UPDATE control SET heartbeat=0')
                if args.once or production:
                    return result
            if args.scheduled:
                record(directory, 'idle')
                print('Sin solicitud pendiente ni ciclo automático vencido.', flush=True)
                return 0
            time.sleep(3)


if __name__ == '__main__':
    raise SystemExit(main())
