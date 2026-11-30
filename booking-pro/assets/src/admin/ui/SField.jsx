import { useState } from '../lib/wp';
import { Field, Input, Textarea, Select, Switch, ColorInput, Button } from './kit';

/**
 * Campo enlazado a un ajuste del plugin (clave "grupo.nombre").
 * type: text | number | switch | select | textarea | color | secret | email | url
 */
export default function SField({ s, k, label, hint, type = 'text', options, placeholder, min, max, step, rows, className, suffix }) {
  const locked = s.locked.includes(k);
  const err = s.errors[k];
  const lockHint = locked ? 'Definido en wp-config.php: se edita desde allí.' : hint;

  if (type === 'switch') {
    return <Switch checked={!!s.value(k)} onChange={(v) => s.set(k, v)} label={label} hint={lockHint} disabled={locked} />;
  }
  if (type === 'secret') return <SecretField s={s} k={k} label={label} hint={lockHint} placeholder={placeholder} locked={locked} err={err} className={className} />;

  let control;
  if (type === 'select') {
    control = <Select value={s.value(k)} onChange={(v) => s.set(k, v)} options={options} disabled={locked} />;
  } else if (type === 'textarea') {
    control = <Textarea value={s.value(k)} onChange={(v) => s.set(k, v)} rows={rows || 3} disabled={locked} placeholder={placeholder} />;
  } else if (type === 'color') {
    control = <ColorInput value={s.value(k)} onChange={(v) => s.set(k, v)} />;
  } else if (type === 'number') {
    control = <Input type="number" value={s.value(k)} onChange={(v) => s.set(k, v === '' ? '' : Number(v))} min={min} max={max} step={step} disabled={locked} />;
  } else {
    control = <Input type={type} value={s.value(k)} onChange={(v) => s.set(k, v)} disabled={locked} placeholder={placeholder} />;
  }
  return (
    <Field label={label} hint={lockHint} error={err} className={className}>
      {suffix ? <div className="bkp-row">{control}<span className="bkp-muted bkp-small" style={{ whiteSpace: 'nowrap' }}>{suffix}</span></div> : control}
    </Field>
  );
}

function SecretField({ s, k, label, hint, placeholder, locked, err, className }) {
  const meta = s.secrets[k] || { set: false, hint: '' };
  const [editing, setEditing] = useState(false);
  const typed = s.value(k);
  const showInput = editing || !meta.set;
  return (
    <Field label={label} hint={locked ? hint : meta.set && !editing ? 'Guardado de forma cifrada. Nunca se muestra completo.' : hint} error={err} className={className}>
      {showInput ? (
        <div className="bkp-row">
          <Input type="password" autoComplete="new-password" value={typed} onChange={(v) => s.set(k, v)} placeholder={placeholder || 'Pega aquí el valor'} disabled={locked} />
          {meta.set ? <Button size="sm" onClick={() => { s.set(k, ''); setEditing(false); }}>Cancelar</Button> : null}
        </div>
      ) : (
        <div className="bkp-row">
          <Input value={meta.hint || '••••••••'} onChange={() => {}} readOnly disabled />
          <Button size="sm" onClick={() => setEditing(true)} disabled={locked}>Reemplazar</Button>
          <Button size="sm" variant="ghost" onClick={() => { if (window.confirm('¿Borrar este valor guardado?')) { s.save({ [k]: '__clear__' }); } }} disabled={locked}>Borrar</Button>
        </div>
      )}
    </Field>
  );
}
