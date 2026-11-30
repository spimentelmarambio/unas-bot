import { useState, useEffect, useRef, useCallback, useMemo, createPortal } from '../lib/wp';
import Icon from './Icon';
import { initials, debounce } from '../lib/format';
import { useToasts, dismissToast } from '../lib/store';

export { Icon };

const cx = (...a) => a.filter(Boolean).join(' ');
export { cx };

/* ---- Hooks ---------------------------------------------------------------------------- */

/** Carga asíncrona con recarga manual; conserva los datos anteriores mientras recarga. */
export function useAsync(fn, deps) {
  const [state, setState] = useState({ loading: true, data: null, error: null });
  const tick = useRef(0);
  const run = useCallback(() => {
    const id = ++tick.current;
    setState((s) => ({ ...s, loading: true, error: null }));
    Promise.resolve()
      .then(fn)
      .then((data) => { if (id === tick.current) setState({ loading: false, data, error: null }); })
      .catch((error) => { if (id === tick.current) setState((s) => ({ loading: false, data: s.data, error })); });
  }, deps); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { run(); }, [run]);
  return { ...state, reload: run };
}

export function useDebounced(value, ms = 300) {
  const [v, setV] = useState(value);
  useEffect(() => { const t = setTimeout(() => setV(value), ms); return () => clearTimeout(t); }, [value, ms]);
  return v;
}

export function useEsc(handler, active = true) {
  useEffect(() => {
    if (!active) return undefined;
    const f = (e) => { if (e.key === 'Escape') handler(); };
    document.addEventListener('keydown', f);
    return () => document.removeEventListener('keydown', f);
  }, [handler, active]);
}

/* ---- Botones / etiquetas ---------------------------------------------------------------- */

export function Button({ variant = 'secondary', size = 'md', icon, iconRight, loading, children, className, block, ...rest }) {
  return (
    <button
      type="button"
      {...rest}
      disabled={rest.disabled || loading}
      className={cx('bkp-btn', `bkp-btn--${variant}`, `bkp-btn--${size}`, block && 'bkp-btn--block', !children && 'bkp-btn--icon', className)}
    >
      {loading ? <span className="bkp-spinner" aria-hidden="true" /> : icon ? <Icon name={icon} size={size === 'sm' ? 16 : 18} /> : null}
      {children ? <span>{children}</span> : null}
      {iconRight && !loading ? <Icon name={iconRight} size={size === 'sm' ? 16 : 18} /> : null}
    </button>
  );
}

export function Badge({ tone = 'neutral', dot, children, className }) {
  return (
    <span className={cx('bkp-badge', `bkp-badge--${tone}`, className)}>
      {dot ? <i className="bkp-badge__dot" /> : null}
      {children}
    </span>
  );
}

export function Avatar({ name, src, color, size = 36 }) {
  const style = { width: size, height: size, fontSize: Math.round(size * 0.38) };
  if (src) return <img className="bkp-avatar" src={src} alt="" style={style} />;
  return <span className="bkp-avatar" style={{ ...style, background: color ? color + '22' : undefined, color: color ? `color-mix(in srgb, ${color} 35%, var(--bkp-text))` : undefined }}>{initials(name)}</span>;
}

export function Spinner({ size = 20 }) {
  return <span className="bkp-spinner bkp-spinner--lg" style={{ width: size, height: size }} aria-label="Cargando" />;
}

export function Skeleton({ h: height = 16, w = '100%', r = 8, className }) {
  // OJO: no usar `h` como nombre de variable en componentes JSX (es la fábrica de elementos).
  return <span className={cx('bkp-skeleton', className)} style={{ height, width: w, borderRadius: r }} />;
}

/* ---- Tarjetas ----------------------------------------------------------------------------- */

export function Card({ title, subtitle, actions, children, className, flush, id }) {
  return (
    <section className={cx('bkp-card', className)} id={id}>
      {title || actions ? (
        <header className="bkp-card__head">
          <div>
            {title ? <h3 className="bkp-card__title">{title}</h3> : null}
            {subtitle ? <p className="bkp-card__sub">{subtitle}</p> : null}
          </div>
          {actions ? <div className="bkp-card__actions">{actions}</div> : null}
        </header>
      ) : null}
      <div className={cx('bkp-card__body', flush && 'bkp-card__body--flush')}>{children}</div>
    </section>
  );
}

export function PageHead({ title, subtitle, actions, back }) {
  return (
    <div className="bkp-pagehead">
      <div>
        {back ? <button className="bkp-pagehead__back" onClick={back.onClick}><Icon name="left" size={16} />{back.label}</button> : null}
        <h1 className="bkp-pagehead__title">{title}</h1>
        {subtitle ? <p className="bkp-pagehead__sub">{subtitle}</p> : null}
      </div>
      {actions ? <div className="bkp-pagehead__actions">{actions}</div> : null}
    </div>
  );
}

export function EmptyState({ icon = 'sparkle', title, text, action }) {
  return (
    <div className="bkp-empty">
      <span className="bkp-empty__icon"><Icon name={icon} size={26} /></span>
      <h4>{title}</h4>
      {text ? <p>{text}</p> : null}
      {action || null}
    </div>
  );
}

export function Notice({ tone = 'info', title, children, action }) {
  const icon = { info: 'info', warning: 'alert', danger: 'alert', success: 'check' }[tone] || 'info';
  return (
    <div className={cx('bkp-notice', `bkp-notice--${tone}`)} role={tone === 'danger' ? 'alert' : 'status'}>
      <Icon name={icon} size={18} />
      <div className="bkp-notice__body">
        {title ? <strong>{title}</strong> : null}
        {children ? <div>{children}</div> : null}
      </div>
      {action || null}
    </div>
  );
}

/* ---- Formularios ---------------------------------------------------------------------------- */

export function Field({ label, hint, error, required, children, className, inline }) {
  return (
    <label className={cx('bkp-field', inline && 'bkp-field--inline', error && 'has-error', className)}>
      {label ? <span className="bkp-field__label">{label}{required ? <em aria-hidden="true"> *</em> : null}</span> : null}
      {children}
      {error ? <span className="bkp-field__error" role="alert">{error}</span> : hint ? <span className="bkp-field__hint">{hint}</span> : null}
    </label>
  );
}

export function Input({ value, onChange, type = 'text', icon, className, ...rest }) {
  const el = (
    <input
      {...rest}
      type={type}
      className={cx('bkp-input', icon && 'bkp-input--icon', className)}
      value={value === null || value === undefined ? '' : value}
      onChange={(e) => onChange && onChange(e.target.value, e)}
    />
  );
  if (!icon) return el;
  return <span className="bkp-input-wrap"><Icon name={icon} size={17} />{el}</span>;
}

export function Textarea({ value, onChange, rows = 3, className, ...rest }) {
  return <textarea {...rest} rows={rows} className={cx('bkp-input bkp-textarea', className)} value={value || ''} onChange={(e) => onChange && onChange(e.target.value, e)} />;
}

export function Select({ value, onChange, options, children, placeholder, className, ...rest }) {
  return (
    <span className={cx('bkp-select-wrap', className)}>
      <select {...rest} className="bkp-input bkp-select" value={value === null || value === undefined ? '' : value} onChange={(e) => onChange && onChange(e.target.value, e)}>
        {placeholder !== undefined ? <option value="">{placeholder}</option> : null}
        {options ? options.map((o) => <option key={o.value} value={o.value} disabled={o.disabled}>{o.label}</option>) : children}
      </select>
      <Icon name="down" size={16} />
    </span>
  );
}

/** Selector de hora en formato 24 h (cada `step` minutos): consistente en cualquier idioma del navegador. */
export function TimeSelect({ value, onChange, step = 15, ...rest }) {
  const opts = [];
  for (let m = 0; m < 24 * 60; m += step) opts.push(`${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`);
  if (value && !opts.includes(value)) opts.push(value), opts.sort();
  return <Select value={value} onChange={onChange} options={opts.map((o) => ({ value: o, label: o }))} className="bkp-timeselect" {...rest} />;
}

export function Switch({ checked, onChange, label, hint, disabled }) {
  return (
    <label className={cx('bkp-switch', disabled && 'is-disabled')}>
      <input type="checkbox" checked={!!checked} disabled={disabled} onChange={(e) => onChange && onChange(e.target.checked)} />
      <span className="bkp-switch__track"><i /></span>
      {label ? <span className="bkp-switch__text"><b>{label}</b>{hint ? <small>{hint}</small> : null}</span> : null}
    </label>
  );
}

export function Checkbox({ checked, onChange, label, disabled }) {
  return (
    <label className={cx('bkp-check', disabled && 'is-disabled')}>
      <input type="checkbox" checked={!!checked} disabled={disabled} onChange={(e) => onChange && onChange(e.target.checked)} />
      <span className="bkp-check__box"><Icon name="check" size={13} /></span>
      {label ? <span>{label}</span> : null}
    </label>
  );
}

export function Segmented({ options, value, onChange, size }) {
  return (
    <div className={cx('bkp-seg', size && `bkp-seg--${size}`)} role="tablist">
      {options.map((o) => (
        <button key={o.value} type="button" role="tab" aria-selected={value === o.value} className={cx(value === o.value && 'is-active')} onClick={() => onChange(o.value)}>
          {o.icon ? <Icon name={o.icon} size={15} /> : null}{o.label}
        </button>
      ))}
    </div>
  );
}

export function Tabs({ tabs, value, onChange }) {
  return (
    <div className="bkp-tabs" role="tablist">
      {tabs.map((t) => (
        <button key={t.value} type="button" role="tab" aria-selected={value === t.value} className={cx('bkp-tab', value === t.value && 'is-active')} onClick={() => onChange(t.value)}>
          {t.icon ? <Icon name={t.icon} size={16} /> : null}{t.label}{t.count !== undefined ? <span className="bkp-tab__count">{t.count}</span> : null}
        </button>
      ))}
    </div>
  );
}

export function ColorInput({ value, onChange }) {
  return (
    <span className="bkp-color">
      <input type="color" value={/^#[0-9a-f]{6}$/i.test(value || '') ? value : '#14B8A6'} onChange={(e) => onChange(e.target.value.toUpperCase())} />
      <Input value={value} onChange={onChange} maxLength={7} />
    </span>
  );
}

export function TagInput({ value = [], onChange, suggestions = [], placeholder = 'Agregar etiqueta' }) {
  const [text, setText] = useState('');
  const add = (t) => {
    const v = t.trim();
    if (v && !value.some((x) => x.toLowerCase() === v.toLowerCase())) onChange([...value, v]);
    setText('');
  };
  return (
    <div className="bkp-tags">
      {value.map((t) => (
        <span key={t} className="bkp-chip">{t}<button type="button" aria-label={`Quitar ${t}`} onClick={() => onChange(value.filter((x) => x !== t))}><Icon name="x" size={12} /></button></span>
      ))}
      <input
        value={text}
        list="bkp-tag-suggest"
        placeholder={placeholder}
        onChange={(e) => setText(e.target.value)}
        onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add(text); } else if (e.key === 'Backspace' && !text && value.length) onChange(value.slice(0, -1)); }}
        onBlur={() => text && add(text)}
      />
      <datalist id="bkp-tag-suggest">{suggestions.map((s) => <option key={s} value={s} />)}</datalist>
    </div>
  );
}

/** Selector de imagen de la biblioteca de medios de WordPress. */
export function MediaPicker({ id, url, onChange, label = 'Elegir imagen', round }) {
  const open = () => {
    if (!window.wp || !window.wp.media) return;
    const frame = window.wp.media({ title: label, button: { text: 'Usar esta imagen' }, multiple: false, library: { type: 'image' } });
    frame.on('select', () => {
      const a = frame.state().get('selection').first().toJSON();
      onChange(a.id, (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url));
    });
    frame.open();
  };
  return (
    <div className="bkp-media">
      <button type="button" className={cx('bkp-media__thumb', round && 'is-round')} onClick={open} aria-label={label}>
        {url ? <img src={url} alt="" /> : <Icon name="image" size={26} />}
      </button>
      <div className="bkp-media__actions">
        <Button size="sm" icon="upload" onClick={open}>{url ? 'Cambiar' : label}</Button>
        {id ? <Button size="sm" variant="ghost" onClick={() => onChange(0, '')}>Quitar</Button> : null}
      </div>
    </div>
  );
}

/* ---- Superposiciones ---------------------------------------------------------------------------- */

function portalTarget() {
  return document.getElementById('bkp-admin-root') || document.body;
}

function useScrollLock() {
  useEffect(() => {
    const prev = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = prev; };
  }, []);
}

export function Modal({ title, subtitle, onClose, children, footer, size = 'md', dismissable = true }) {
  useScrollLock();
  useEsc(onClose, dismissable);
  const ref = useRef(null);
  useEffect(() => { if (ref.current) ref.current.focus(); }, []);
  return createPortal(
    <div className="bkp-overlay" onMouseDown={(e) => { if (dismissable && e.target === e.currentTarget) onClose(); }}>
      <div className={cx('bkp-modal', `bkp-modal--${size}`)} role="dialog" aria-modal="true" aria-label={title} tabIndex={-1} ref={ref}>
        <header className="bkp-modal__head">
          <div><h3>{title}</h3>{subtitle ? <p>{subtitle}</p> : null}</div>
          <Button variant="ghost" icon="x" onClick={onClose} aria-label="Cerrar" />
        </header>
        <div className="bkp-modal__body">{children}</div>
        {footer ? <footer className="bkp-modal__foot">{footer}</footer> : null}
      </div>
    </div>,
    portalTarget()
  );
}

export function Drawer({ title, subtitle, onClose, children, footer, width = 520, actions }) {
  useScrollLock();
  useEsc(onClose);
  return createPortal(
    <div className="bkp-overlay bkp-overlay--drawer" onMouseDown={(e) => { if (e.target === e.currentTarget) onClose(); }}>
      <aside className="bkp-drawer" style={{ width }} role="dialog" aria-modal="true" aria-label={typeof title === 'string' ? title : 'Detalle'}>
        <header className="bkp-drawer__head">
          <div className="bkp-drawer__titles">{typeof title === 'string' ? <h3>{title}</h3> : title}{subtitle ? <p>{subtitle}</p> : null}</div>
          <div className="bkp-drawer__actions">{actions}<Button variant="ghost" icon="x" onClick={onClose} aria-label="Cerrar" /></div>
        </header>
        <div className="bkp-drawer__body">{children}</div>
        {footer ? <footer className="bkp-drawer__foot">{footer}</footer> : null}
      </aside>
    </div>,
    portalTarget()
  );
}

/* Confirmación imperativa: const ok = await confirm({ title, message, confirmLabel, tone }) */
let confirmHost = null;
export function confirm(opts) {
  return new Promise((resolve) => {
    if (!confirmHost) { resolve(window.confirm(opts.message || opts.title)); return; }
    confirmHost({ ...opts, resolve });
  });
}

export function ConfirmHost() {
  const [state, setState] = useState(null);
  const [text, setText] = useState('');
  useEffect(() => { confirmHost = (s) => { setText(''); setState(s); }; return () => { confirmHost = null; }; }, []);
  if (!state) return null;
  const close = (v) => { state.resolve(v); setState(null); };
  return (
    <Modal
      title={state.title}
      size="sm"
      onClose={() => close(false)}
      footer={(
        <>
          <Button onClick={() => close(false)}>{state.cancelLabel || 'Cancelar'}</Button>
          <Button variant={state.tone === 'danger' ? 'danger' : 'primary'} disabled={state.requireText && text !== state.requireText} onClick={() => close(text || true)}>{state.confirmLabel || 'Confirmar'}</Button>
        </>
      )}
    >
      {state.message ? <p className="bkp-confirm__msg">{state.message}</p> : null}
      {state.input ? <Field label={state.input}><Textarea value={text} onChange={setText} rows={2} /></Field> : null}
      {state.requireText ? <Field label={`Escribe "${state.requireText}" para continuar`}><Input value={text} onChange={setText} /></Field> : null}
    </Modal>
  );
}

export function Toasts() {
  const list = useToasts();
  return createPortal(
    <div className="bkp-toasts" aria-live="polite">
      {list.map((t) => (
        <div key={t.id} className={cx('bkp-toast', `bkp-toast--${t.tone}`)} role="status">
          <Icon name={t.tone === 'danger' ? 'alert' : t.tone === 'info' ? 'info' : 'check'} size={18} />
          <span>{t.message}</span>
          <button type="button" aria-label="Cerrar" onClick={() => dismissToast(t.id)}><Icon name="x" size={14} /></button>
        </div>
      ))}
    </div>,
    portalTarget()
  );
}

/** Menú contextual simple (botón ⋯). */
export function Menu({ items, align = 'right' }) {
  const [open, setOpen] = useState(false);
  const ref = useRef(null);
  useEffect(() => {
    if (!open) return undefined;
    const f = (e) => { if (ref.current && !ref.current.contains(e.target)) setOpen(false); };
    document.addEventListener('mousedown', f);
    return () => document.removeEventListener('mousedown', f);
  }, [open]);
  return (
    <span className="bkp-menu" ref={ref}>
      <Button variant="ghost" size="sm" icon="more" aria-label="Más acciones" onClick={(e) => { e.stopPropagation(); setOpen(!open); }} />
      {open ? (
        <div className={cx('bkp-menu__list', `is-${align}`)} role="menu">
          {items.filter(Boolean).map((it) => (
            <button key={it.label} type="button" role="menuitem" className={cx(it.danger && 'is-danger')} onClick={(e) => { e.stopPropagation(); setOpen(false); it.onClick(); }}>
              {it.icon ? <Icon name={it.icon} size={16} /> : null}{it.label}
            </button>
          ))}
        </div>
      ) : null}
    </span>
  );
}

/* ---- Tablas ---------------------------------------------------------------------------------------- */

export function DataTable({ columns, rows, onRowClick, loading, empty, rowKey = (r) => r.id, dense }) {
  if (loading && !rows.length) {
    return (
      <div className="bkp-table-wrap">
        <table className="bkp-table"><tbody>{Array.from({ length: 6 }).map((_, i) => (
          <tr key={i}>{columns.map((c) => <td key={c.key}><Skeleton h={14} w={c.skeleton || '70%'} /></td>)}</tr>
        ))}</tbody></table>
      </div>
    );
  }
  if (!rows.length) return empty || null;
  return (
    <div className={cx('bkp-table-wrap', loading && 'is-loading')}>
      <table className={cx('bkp-table', 'bkp-table--cards', dense && 'bkp-table--dense')}>
        <thead>
          <tr>{columns.map((c) => <th key={c.key} className={cx(c.align && `is-${c.align}`, c.hideOnMobile && 'hide-sm')} style={c.width ? { width: c.width } : undefined}>{c.label}</th>)}</tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={rowKey(r)} className={cx(onRowClick && 'is-clickable')} onClick={onRowClick ? () => onRowClick(r) : undefined} tabIndex={onRowClick ? 0 : undefined} onKeyDown={onRowClick ? (e) => { if (e.key === 'Enter') onRowClick(r); } : undefined}>
              {columns.map((c) => <td key={c.key} data-label={c.label} className={cx(c.align && `is-${c.align}`, c.hideOnMobile && 'hide-sm')}>{c.render ? c.render(r) : r[c.key]}</td>)}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function Pagination({ page, pages, total, perPage, onChange }) {
  if (pages <= 1 && !total) return null;
  const from = (page - 1) * perPage + 1;
  const to = Math.min(total, page * perPage);
  return (
    <div className="bkp-pagination">
      <span>{total ? `${from}–${to} de ${total}` : ''}</span>
      <div>
        <Button size="sm" icon="left" disabled={page <= 1} onClick={() => onChange(page - 1)} aria-label="Página anterior" />
        <span className="bkp-pagination__page">{page} / {Math.max(1, pages)}</span>
        <Button size="sm" icon="right" disabled={page >= pages} onClick={() => onChange(page + 1)} aria-label="Página siguiente" />
      </div>
    </div>
  );
}

/** Barra de filtros con búsqueda con debounce. */
export function SearchBox({ value, onChange, placeholder = 'Buscar…' }) {
  const [local, setLocal] = useState(value || '');
  const fire = useMemo(() => debounce(onChange, 350), []); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { setLocal(value || ''); }, [value]);
  return (
    <Input icon="search" value={local} placeholder={placeholder} onChange={(v) => { setLocal(v); fire(v); }} aria-label={placeholder} />
  );
}

export function StatCard({ icon, tone = 'primary', label, value, hint, delta, spark, loading }) {
  return (
    <div className="bkp-stat">
      <div className="bkp-stat__top">
        <span className={cx('bkp-stat__icon', `is-${tone}`)}><Icon name={icon} size={18} /></span>
        <span className="bkp-stat__label">{label}</span>
      </div>
      {loading ? <Skeleton h={34} w="60%" r={8} className="bkp-stat__skel" /> : <div className="bkp-stat__value">{value}</div>}
      <div className="bkp-stat__foot">
        {delta && !loading ? (
          <span className={cx('bkp-delta', `is-${delta.dir}`)}>
            <Icon name={delta.dir === 'down' ? 'trendDown' : 'trendUp'} size={14} />{delta.value}%
          </span>
        ) : null}
        {hint ? <span className="bkp-stat__hint">{hint}</span> : null}
      </div>
      {spark || null}
    </div>
  );
}

export function copyText(text) {
  if (navigator.clipboard && navigator.clipboard.writeText) return navigator.clipboard.writeText(text);
  const t = document.createElement('textarea');
  t.value = text;
  document.body.appendChild(t);
  t.select();
  document.execCommand('copy');
  document.body.removeChild(t);
  return Promise.resolve();
}
