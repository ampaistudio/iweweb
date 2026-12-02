import { useEffect, useState } from 'react';
import { api, type MaintenanceState } from '../../api/client';
import { Card } from '../ui/Card';
import { Button } from '../ui/Button';

function formatDuration(totalSeconds: number) {
  const hours = Math.floor(totalSeconds / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);
  const seconds = totalSeconds % 60;
  return [hours ? `${hours} h` : '', hours || minutes ? `${minutes} min` : '', `${seconds} s`]
    .filter(Boolean).join(' ');
}

export function UpdatePlanSection({ diagnosedRelease, onReleaseChanged }: {
  diagnosedRelease?: string;
  onReleaseChanged: () => Promise<void>;
}) {
  const [snapshot, setSnapshot] = useState<{ state: MaintenanceState; observedAt: number } | null>(null);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [observedNow, setObservedNow] = useState(0);
  const state = snapshot?.state;
  const ticking = Boolean(state?.busy && state.online && state.elapsedSeconds != null);

  useEffect(() => {
    if (!state?.busy && state?.release && diagnosedRelease && state.release !== diagnosedRelease) {
      void onReleaseChanged();
    }
  }, [state?.busy, state?.release, diagnosedRelease, onReleaseChanged]);

  useEffect(() => {
    if (!ticking || error) return;
    const timer = window.setInterval(() => setObservedNow(performance.now()), 1000);
    return () => window.clearInterval(timer);
  }, [ticking, error]);

  useEffect(() => {
    if (saving) return;
    let active = true;
    let timer: ReturnType<typeof setTimeout>;
    async function refresh() {
      try {
        const result = await api.health.maintenance();
        if (active) { setSnapshot({ state: result, observedAt: performance.now() }); setError(''); }
      } catch (err) {
        if (active) { setError((err as Error).message); }
      } finally {
        if (active) timer = setTimeout(refresh, 5000);
      }
    }
    void refresh();
    return () => { active = false; clearTimeout(timer); };
  }, [saving]);

  async function submit(command: { start: true } | { automatic: boolean }) {
    setSaving(true);
    try {
      setSnapshot({ state: await api.health.maintenance(command), observedAt: performance.now() });
      setError('');
    }
    catch (err) { setError((err as Error).message); }
    finally { setSaving(false); }
  }

  const elapsed = state?.elapsedSeconds;
  const elapsedLabel = elapsed == null ? null : formatDuration(elapsed + (
    ticking && !error && snapshot ? Math.max(0, Math.floor((observedNow - snapshot.observedAt) / 1000)) : 0
  ));
  const waiting = saving || (!state && !error) || Boolean(state?.busy && state.online && !error);
  const result = !state?.busy && state?.phase === 'completed'
    ? state.applied === 0 ? 'No había actualizaciones elegibles.'
      : 'Se aplicaron todas las actualizaciones elegibles.'
    : null;

  return <Card className="p-6 space-y-4">
    <h2 className="text-lg font-bold text-primary">Actualizaciones del sitio</h2>
    <p className="text-sm text-secondary">El ejecutor prueba y aplica una tanda por vez.</p>
    <div className="flex flex-wrap items-center gap-5">
      <Button disabled={!state?.online || state.busy || saving || Boolean(error)} onClick={() => submit({ start: true })}>Actualizar ahora</Button>
      <label className="flex items-center gap-2">
        <input type="checkbox" role="switch" checked={state?.automatic ?? false} disabled={!state?.online || saving || Boolean(error)}
          onChange={event => submit({ automatic: event.target.checked })} />
        Actualizaciones automáticas
      </label>
    </div>
    {waiting && <progress className="h-2 w-full max-w-xs" aria-label="Progreso de la actualización" />}
    <p role="status" className="text-sm text-secondary">
      {error || (state && !state.online && state.busy ? 'Ejecutor desconectado. El resultado aún no está confirmado.'
        : result || state?.message || 'Consultando ejecutor…')}
    </p>
    {state && !state.online && !state.busy && !error && <p className="text-sm text-secondary">Ejecutor desconectado.</p>}
    <div className="flex flex-wrap gap-x-5 gap-y-1 text-sm text-secondary">
      {elapsedLabel && <p>{state?.busy ? 'Tiempo transcurrido' : 'Duración del último ciclo'} <strong className="tabular-nums">{elapsedLabel}</strong></p>}
      {state?.applied != null && <p><strong>{state.applied}</strong> dependencias aplicadas en <strong>{state.batches ?? 0}</strong> tandas</p>}
      {state?.deferred ? <p><strong>{state.deferred}</strong> dependencias fuera de la política automática</p> : null}
    </div>
  </Card>;
}
