import { useState, useEffect, useCallback, useRef } from 'react';
import { api } from '../../api/client';
import type { SiteHealthStatusResponse, BackupItem } from '../../api/types';
import { useToast } from '../ui/ToastContext';

export function useSiteHealthState() {
  const [healthData, setHealthData] = useState<SiteHealthStatusResponse | null>(null);
  const [backups, setBackups] = useState<BackupItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [creatingBackup, setCreatingBackup] = useState(false);
  const [sendingTelegram, setSendingTelegram] = useState(false);
  const [activeTab, setActiveTab] = useState<'all' | 'web' | 'dashboard'>('all');
  const statusRequest = useRef(0);

  const { success, error } = useToast();

  const loadStatus = useCallback(async (forceRefresh = false) => {
    const request = ++statusRequest.current;
    const status = await api.health.getStatus(forceRefresh);
    if (status && request === statusRequest.current) setHealthData(status);
  }, []);

  const refreshAfterUpdate = useCallback(async () => {
    try {
      await loadStatus();
    } catch {
      error('No se pudieron refrescar los indicadores. Usá Comprobar ahora para reintentar.');
    }
  }, [loadStatus, error]);

  const loadData = useCallback(async (forceRefresh = false) => {
    try {
      if (forceRefresh) setRefreshing(true);
      else setLoading(true);

      const [, backupsRes] = await Promise.all([
        loadStatus(forceRefresh),
        api.health.listBackups(),
      ]);

      if (backupsRes && backupsRes.backups) {
        setBackups(backupsRes.backups);
      }
      if (forceRefresh) {
        success('Diagnóstico de versiones actualizado desde los registros oficiales.');
      }
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al cargar el diagnóstico de salud';
      error(msg);
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [loadStatus, success, error]);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  const handleCreateBackup = async () => {
    try {
      setCreatingBackup(true);
      const res = await api.health.createBackup();
      if (res) {
        success(`Respaldo creado con éxito (${res.size_human}).`);
        // Refresh backups list
        const backupsRes = await api.health.listBackups();
        if (backupsRes && backupsRes.backups) {
          setBackups(backupsRes.backups);
        }
      }
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al generar el respaldo';
      error(msg);
    } finally {
      setCreatingBackup(false);
    }
  };

  const handleNotifyTelegram = async () => {
    try {
      setSendingTelegram(true);
      await api.health.notifyTelegram();
      success('Reporte de salud enviado correctamente al canal de Telegram.');
    } catch (err: unknown) {
      const msg = err instanceof Error ? err.message : 'Error al enviar la notificación por Telegram';
      error(msg);
    } finally {
      setSendingTelegram(false);
    }
  };

  return {
    healthData,
    backups,
    loading,
    refreshing,
    creatingBackup,
    sendingTelegram,
    activeTab,
    setActiveTab,
    loadData,
    refreshAfterUpdate,
    handleCreateBackup,
    handleNotifyTelegram,
  };
}

