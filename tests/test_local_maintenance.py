import json
from pathlib import Path
import runpy
import sqlite3
import tempfile
import unittest
from unittest.mock import patch

worker = runpy.run_path(str(Path(__file__).resolve().parents[1] / 'scripts/local-maintenance.py'))
cycle = worker['cycle']


class LocalReleaseTests(unittest.TestCase):
    def test_versions(self):
        choose = worker['next_version']
        versions = ['1.0.2', '1.1.5', '1.1.9', '1.2.0-beta.1', '2.0.0']
        self.assertEqual(choose('1.0.1', '2.0.0', versions), '1.0.2')
        self.assertEqual(choose('1.0.2', '2.0.0', versions), '1.1.9')
        self.assertIsNone(choose('1.1.9', '2.0.0', versions))
        self.assertIsNone(choose('0.1.0', '0.1.1', ['0.1.1']))

    def test_tiptap_batch_recalculates_its_locked_peers(self):
        update = worker['update_dependencies']
        with tempfile.TemporaryDirectory() as tmp:
            app = Path(tmp)
            package = '@tiptap/extension-placeholder'
            manifest = {'dependencies': {package: '3.34.0', 'react': '19.3.1'}}
            lock_path = app / 'package-lock.json'
            locked = {
                '': manifest,
                'node_modules/' + package: {'version': '3.34.0'},
                'node_modules/@tiptap/extensions': {'version': '3.34.0'},
                'node_modules/example/node_modules/@tiptap/core': {'version': '3.34.0'},
                'node_modules/react': {'version': '19.3.1'},
            }
            (app / 'package.json').write_text(json.dumps(manifest))
            lock_path.write_text(json.dumps({'lockfileVersion': 3, 'packages': locked}))

            def resolve(args, directory):
                self.assertEqual(directory, app)
                self.assertIn('--strict-peer-deps', args)
                lock = worker['read'](lock_path)
                self.assertEqual(lock['packages'], {'': manifest, 'node_modules/react': locked['node_modules/react']})
                lock['packages']['node_modules/' + package] = {'version': '3.35.1'}
                lock_path.write_text(json.dumps(lock))

            with patch.dict(update.__globals__, run=resolve):
                update(app, {package: '3.35.1'})

    def test_failed_post_activation_restores_previous_release(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp).resolve()
            previous = directory / 'release-old'
            def fake_snapshot(work=None):
                if work:
                    for app in worker['APPS']:
                        (work / app).mkdir(parents=True, exist_ok=True)
                return 'fingerprint'
            for app in worker['APPS']:
                (previous / app).mkdir(parents=True, exist_ok=True)
                for name in worker['MANIFESTS']:
                    (previous / app / name).write_text('{}')
            (previous / 'source').write_text('fingerprint')
            worker['switch'](directory / 'active', previous)
            def fail_check(active):
                self.assertNotEqual(active.resolve(), previous)
                raise ValueError('fallo de prueba')
            with patch.dict(cycle.__globals__, snapshot=fake_snapshot, direct=lambda app: {},
                            choose=lambda work, registry: ((Path('.'), {'lib':'1.0.2'}), 0),
                            prepare=lambda *args: None, browser_checks=fail_check):
                progress = []
                with self.assertRaisesRegex(ValueError, 'fallo de prueba'):
                    cycle(directory, lambda message, **update: progress.append(update))
            self.assertFalse(any(update.get('applied') for update in progress))
            self.assertEqual((directory / 'active').resolve(), previous)
            self.assertEqual(list(directory.glob('release-*')), [previous])

    def test_interrupted_first_activation_recovers_baseline(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp).resolve()
            release = directory / 'release-new'
            release.mkdir()
            worker['switch'](directory / 'active', release)
            (directory / 'rollback.json').write_text(json.dumps(None))
            worker['recover'](directory)
            self.assertFalse((directory / 'active').is_symlink())

    def test_no_eligible_batch_preserves_active_release(self):
        with tempfile.TemporaryDirectory() as tmp:
            directory = Path(tmp).resolve()
            previous = directory / 'release-old'
            for app in worker['APPS']:
                (previous / app).mkdir(parents=True, exist_ok=True)
                for name in worker['MANIFESTS']:
                    (previous / app / name).write_text('{}')
            (previous / 'source').write_text('fingerprint')
            worker['switch'](directory / 'active', previous)

            def snapshot(work=None):
                if work:
                    (work / 'admin-panel').mkdir()
                return 'fingerprint'

            with patch.dict(cycle.__globals__, snapshot=snapshot, direct=lambda app: {},
                            choose=lambda work, registry: (None, 2), audit=lambda app: set()):
                progress = []
                result = cycle(directory, lambda message, **update: progress.append(update))

            self.assertIn('fuera de la política automática: 2', result)
            self.assertEqual(progress[-1], {'phase': 'completed', 'deferred': 2})
            self.assertEqual((directory / 'active').resolve(), previous)
            self.assertFalse((directory / 'rollback.json').exists())

    def test_initialize_control_preserves_settings_and_marks_interrupted_cycle(self):
        with sqlite3.connect(':memory:') as db:
            db.execute('CREATE TABLE control(id INTEGER PRIMARY KEY, automatic INTEGER, requested INTEGER, running INTEGER, heartbeat INTEGER, last_run INTEGER, message TEXT)')
            db.execute("INSERT INTO control VALUES (1,1,0,1,120,100,'Compilando…')")
            worker['initialize_control'](db)
            automatic, running, raw = db.execute('SELECT automatic,running,progress FROM control').fetchone()
            self.assertEqual((automatic, running), (1, 0))
            self.assertEqual(json.loads(raw), {'phase': 'interrupted', 'finishedAt': 120})


if __name__ == '__main__':
    unittest.main()
