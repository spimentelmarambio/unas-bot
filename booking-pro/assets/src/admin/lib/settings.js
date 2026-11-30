import { useState } from './wp';
import { api } from './api';
import { toast } from './store';
import { useAsync } from '../ui/kit';

/**
 * Estado del formulario de ajustes: carga, borrador local, guardado parcial.
 * Los secretos nunca vuelven del servidor; se envían solo si el usuario escribe uno nuevo.
 */
export function useSettings() {
  const { data, loading, error, reload } = useAsync(() => api.get('/settings'), []);
  const [draft, setDraft] = useState({});
  const [saving, setSaving] = useState(false);
  const [errors, setErrors] = useState({});

  const value = (k) => (k in draft ? draft[k] : data ? data.values[k] : '');
  const set = (k, v) => setDraft((d) => ({ ...d, [k]: v }));
  const dirty = Object.keys(draft).length > 0;

  async function save(extra, silent) {
    setSaving(true);
    setErrors({});
    try {
      await api.put('/settings', { values: { ...draft, ...(extra || {}) } });
      setDraft({});
      await reload();
      if (!silent) toast('Cambios guardados');
      return true;
    } catch (e) {
      setErrors(e.fields || {});
      toast(e.message, 'danger');
      return false;
    } finally {
      setSaving(false);
    }
  }

  return {
    data,
    loading,
    error,
    value,
    set,
    dirty,
    save,
    saving,
    errors,
    reset: () => setDraft({}),
    reload,
    secrets: (data && data.secrets) || {},
    locked: (data && data.locked) || [],
    pages: (data && data.pages) || [],
    site: (data && data.site) || {},
  };
}
