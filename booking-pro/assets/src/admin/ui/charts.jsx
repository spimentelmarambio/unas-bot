// Gráficos propios en SVG: livianos, interactivos y con el mismo lenguaje visual del panel.
import { useState, useRef, useEffect, useMemo } from '../lib/wp';
import { fmtDateStr, addDays, weekStart } from '../lib/format';

function useWidth() {
  const ref = useRef(null);
  const [w, setW] = useState(640);
  useEffect(() => {
    if (!ref.current) return undefined;
    const ro = new ResizeObserver((es) => { const cw = es[0].contentRect.width; if (cw > 0) setW(Math.round(cw)); });
    ro.observe(ref.current);
    setW(Math.round(ref.current.getBoundingClientRect().width) || 640);
    return () => ro.disconnect();
  }, []);
  return [ref, w];
}

function niceMax(v) {
  if (v <= 0) return 4;
  const p = Math.pow(10, Math.floor(Math.log10(v)));
  const n = v / p;
  const m = n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10;
  return m * p;
}

/** Interpolación cúbica monótona (Fritsch–Carlson): suave y SIN sobreoscilaciones bajo/sobre los datos. */
function smoothPath(pts) {
  const n = pts.length;
  if (n === 0) return '';
  if (n === 1) return `M${pts[0][0]},${pts[0][1]}`;
  if (n === 2) return `M${pts[0][0]},${pts[0][1]} L${pts[1][0]},${pts[1][1]}`;
  const dx = [];
  const m = [];
  for (let i = 0; i < n - 1; i++) {
    dx[i] = pts[i + 1][0] - pts[i][0] || 1e-6;
    m[i] = (pts[i + 1][1] - pts[i][1]) / dx[i];
  }
  const t = [m[0]];
  for (let i = 1; i < n - 1; i++) t[i] = m[i - 1] * m[i] <= 0 ? 0 : (m[i - 1] + m[i]) / 2;
  t[n - 1] = m[n - 2];
  for (let i = 0; i < n - 1; i++) {
    if (m[i] === 0) { t[i] = 0; t[i + 1] = 0; continue; }
    const a = t[i] / m[i];
    const b = t[i + 1] / m[i];
    const s2 = a * a + b * b;
    if (s2 > 9) { const tau = 3 / Math.sqrt(s2); t[i] = tau * a * m[i]; t[i + 1] = tau * b * m[i]; }
  }
  let d = `M${pts[0][0]},${pts[0][1]}`;
  for (let i = 0; i < n - 1; i++) {
    const h3 = dx[i] / 3;
    d += ` C${pts[i][0] + h3},${pts[i][1] + t[i] * h3} ${pts[i + 1][0] - h3},${pts[i + 1][1] - t[i + 1] * h3} ${pts[i + 1][0]},${pts[i + 1][1]}`;
  }
  return d;
}

function labelFor(key, group) {
  if (/^\d{4}-\d{2}$/.test(key)) return fmtDateStr(key + '-01', { month: 'short', year: '2-digit' });
  if (group === 'week') return fmtDateStr(key, { day: 'numeric', month: 'short' });
  return fmtDateStr(key, { day: 'numeric', month: 'short' });
}

/**
 * Área/línea con comparación. data: [{ key, a, b }]  (b = período anterior, opcional)
 */
export function AreaChart({ data, height = 260, format = (v) => v, group = 'day', nameA = 'Actual', nameB = 'Período anterior', color = 'var(--bkp-accent)' }) {
  const [ref, w] = useWidth();
  const [hover, setHover] = useState(null);
  const pad = { l: 46, r: 12, t: 14, b: 26 };
  const iw = Math.max(10, w - pad.l - pad.r);
  const ih = height - pad.t - pad.b;
  const hasB = data.some((d) => d.b > 0);
  const max = niceMax(Math.max(0, ...data.map((d) => Math.max(d.a || 0, d.b || 0))));
  const x = (i) => pad.l + (data.length <= 1 ? iw / 2 : (i / (data.length - 1)) * iw);
  const y = (v) => pad.t + ih - (v / max) * ih;
  const ptsA = data.map((d, i) => [x(i), y(d.a || 0)]);
  const ptsB = data.map((d, i) => [x(i), y(d.b || 0)]);
  const lineA = smoothPath(ptsA);
  const area = ptsA.length ? `${lineA} L${ptsA[ptsA.length - 1][0]},${pad.t + ih} L${ptsA[0][0]},${pad.t + ih} Z` : '';
  const ticks = [0, 0.25, 0.5, 0.75, 1].map((f) => f * max);
  const step = Math.max(1, Math.ceil(data.length / Math.max(2, Math.floor(iw / 78))));

  const onMove = (e) => {
    const rect = e.currentTarget.getBoundingClientRect();
    const px = e.clientX - rect.left - pad.l;
    const i = Math.round((px / iw) * (data.length - 1));
    setHover(Math.max(0, Math.min(data.length - 1, i)));
  };
  const hd = hover !== null ? data[hover] : null;
  const tipLeft = hover !== null ? Math.min(Math.max(x(hover), 90), w - 90) : 0;

  return (
    <div className="bkp-chart" ref={ref} style={{ height }}>
      <svg width={w} height={height} role="img" aria-label="Gráfico de evolución" onMouseMove={onMove} onMouseLeave={() => setHover(null)}>
        <defs>
          <linearGradient id="bkp-area-g" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stopColor={color} stopOpacity="0.28" />
            <stop offset="100%" stopColor={color} stopOpacity="0" />
          </linearGradient>
        </defs>
        {ticks.map((t) => (
          <g key={t}>
            <line x1={pad.l} x2={w - pad.r} y1={y(t)} y2={y(t)} className="bkp-chart__grid" />
            <text x={pad.l - 8} y={y(t) + 4} textAnchor="end" className="bkp-chart__tick">{format(t, true)}</text>
          </g>
        ))}
        {data.map((d, i) => (i % step === 0 ? <text key={d.key} x={x(i)} y={height - 6} textAnchor="middle" className="bkp-chart__tick">{labelFor(d.key, group)}</text> : null))}
        {hasB ? <path d={smoothPath(ptsB)} className="bkp-chart__line-b" fill="none" /> : null}
        <path d={area} fill="url(#bkp-area-g)" />
        <path d={lineA} className="bkp-chart__line" fill="none" stroke={color} />
        {hover !== null ? (
          <g>
            <line x1={x(hover)} x2={x(hover)} y1={pad.t} y2={pad.t + ih} className="bkp-chart__cursor" />
            <circle cx={x(hover)} cy={y(hd.a || 0)} r="5" fill={color} className="bkp-chart__dot" />
            {hasB ? <circle cx={x(hover)} cy={y(hd.b || 0)} r="4" className="bkp-chart__dot-b" /> : null}
          </g>
        ) : null}
      </svg>
      {hd ? (
        <div className="bkp-tooltip" style={{ left: tipLeft, top: 8 }}>
          <b>{labelFor(hd.key, group)}</b>
          <div><i style={{ background: color }} />{nameA}<strong>{format(hd.a || 0)}</strong></div>
          {hasB ? <div><i className="is-b" />{nameB}<strong>{format(hd.b || 0)}</strong></div> : null}
        </div>
      ) : null}
    </div>
  );
}

/** Barras apiladas: a (principal) y b (secundaria, p.ej. canceladas). */
export function BarChart({ data, height = 260, group = 'day', nameA = 'Reservas', nameB = 'Canceladas' }) {
  const [ref, w] = useWidth();
  const [hover, setHover] = useState(null);
  const pad = { l: 34, r: 8, t: 14, b: 26 };
  const iw = Math.max(10, w - pad.l - pad.r);
  const ih = height - pad.t - pad.b;
  const max = niceMax(Math.max(1, ...data.map((d) => (d.a || 0) + (d.b || 0))));
  const slot = iw / Math.max(1, data.length);
  const bw = Math.max(3, Math.min(34, slot * 0.62));
  const y = (v) => pad.t + ih - (v / max) * ih;
  const ticks = [0, 0.5, 1].map((f) => Math.round(f * max));
  const step = Math.max(1, Math.ceil(data.length / Math.max(2, Math.floor(iw / 70))));
  const hd = hover !== null ? data[hover] : null;
  return (
    <div className="bkp-chart" ref={ref} style={{ height }}>
      <svg width={w} height={height} role="img" aria-label="Gráfico de reservas" onMouseLeave={() => setHover(null)}>
        {ticks.map((t) => (
          <g key={t}>
            <line x1={pad.l} x2={w - pad.r} y1={y(t)} y2={y(t)} className="bkp-chart__grid" />
            <text x={pad.l - 8} y={y(t) + 4} textAnchor="end" className="bkp-chart__tick">{t}</text>
          </g>
        ))}
        {data.map((d, i) => {
          const cx0 = pad.l + slot * i + slot / 2;
          const ha = ((d.a || 0) / max) * ih;
          const hb = ((d.b || 0) / max) * ih;
          return (
            <g key={d.key} onMouseEnter={() => setHover(i)}>
              <rect x={pad.l + slot * i} y={pad.t} width={slot} height={ih} fill="transparent" />
              <rect x={cx0 - bw / 2} y={pad.t + ih - ha} width={bw} height={ha} rx={Math.min(5, bw / 2)} className={'bkp-bar' + (hover === i ? ' is-hover' : '')} />
              {hb > 0 ? <rect x={cx0 - bw / 2} y={pad.t + ih - ha - hb - 2} width={bw} height={hb} rx={Math.min(5, bw / 2)} className="bkp-bar bkp-bar--b" /> : null}
              {i % step === 0 ? <text x={cx0} y={height - 6} textAnchor="middle" className="bkp-chart__tick">{labelFor(d.key, group)}</text> : null}
            </g>
          );
        })}
      </svg>
      {hd ? (
        <div className="bkp-tooltip" style={{ left: Math.min(Math.max(pad.l + slot * hover + slot / 2, 80), w - 80), top: 6 }}>
          <b>{labelFor(hd.key, group)}</b>
          <div><i className="is-bar" />{nameA}<strong>{hd.a || 0}</strong></div>
          <div><i className="is-barb" />{nameB}<strong>{hd.b || 0}</strong></div>
        </div>
      ) : null}
    </div>
  );
}

export function Donut({ segments, size = 168, thickness = 18, centerValue, centerLabel }) {
  const total = segments.reduce((s, x) => s + x.value, 0);
  const r = (size - thickness) / 2;
  const c = 2 * Math.PI * r;
  let acc = 0;
  return (
    <div className="bkp-donut" style={{ width: size, height: size }}>
      <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`} role="img" aria-label="Distribución">
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" className="bkp-donut__track" strokeWidth={thickness} />
        {total > 0 ? segments.filter((s) => s.value > 0).map((s) => {
          const len = (s.value / total) * c;
          const el = (
            <circle key={s.label} cx={size / 2} cy={size / 2} r={r} fill="none" stroke={s.color} strokeWidth={thickness} strokeDasharray={`${Math.max(0, len - 3)} ${c - Math.max(0, len - 3)}`} strokeDashoffset={-acc} strokeLinecap="round" transform={`rotate(-90 ${size / 2} ${size / 2})`}>
              <title>{`${s.label}: ${s.value}`}</title>
            </circle>
          );
          acc += len;
          return el;
        }) : null}
      </svg>
      <div className="bkp-donut__center"><strong>{centerValue}</strong><span>{centerLabel}</span></div>
    </div>
  );
}

export function Ring({ value, size = 76, thickness = 9, color = 'var(--bkp-accent)', children }) {
  const r = (size - thickness) / 2;
  const c = 2 * Math.PI * r;
  const v = Math.max(0, Math.min(100, value || 0));
  return (
    <div className="bkp-ring" style={{ width: size, height: size }}>
      <svg width={size} height={size} viewBox={`0 0 ${size} ${size}`}>
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" className="bkp-donut__track" strokeWidth={thickness} />
        <circle cx={size / 2} cy={size / 2} r={r} fill="none" stroke={color} strokeWidth={thickness} strokeLinecap="round" strokeDasharray={`${(v / 100) * c} ${c}`} transform={`rotate(-90 ${size / 2} ${size / 2})`} style={{ transition: 'stroke-dasharray .8s cubic-bezier(.2,.8,.2,1)' }} />
      </svg>
      <div className="bkp-ring__label">{children}</div>
    </div>
  );
}

export function Sparkline({ values, width = 96, height = 30, color = 'var(--bkp-accent)' }) {
  if (!values || values.length < 2) return null;
  const max = Math.max(1, ...values);
  const pts = values.map((v, i) => [(i / (values.length - 1)) * (width - 2) + 1, height - 3 - (v / max) * (height - 8)]);
  return (
    <svg width={width} height={height} className="bkp-spark" aria-hidden="true">
      <path d={smoothPath(pts)} fill="none" stroke={color} strokeWidth="2" strokeLinecap="round" />
    </svg>
  );
}

/** Mapa de calor tipo "contribuciones": semanas × días de la semana. */
export function Heatmap({ data, end, weeks = 17 }) {
  const cells = useMemo(() => {
    const last = weekStart(end);
    const start = addDays(last, -(weeks - 1) * 7);
    const out = [];
    for (let w = 0; w < weeks; w++) {
      for (let d = 0; d < 7; d++) {
        const date = addDays(start, w * 7 + d);
        out.push({ date, n: data[date] || 0, w, d, future: date > end });
      }
    }
    return out;
  }, [data, end, weeks]);
  const max = Math.max(1, ...cells.map((c) => c.n));
  const level = (n) => (n === 0 ? 0 : Math.min(4, Math.ceil((n / max) * 4)));
  const labels = ['L', 'M', 'X', 'J', 'V', 'S', 'D'];
  return (
    <div className="bkp-heatwrap">
      <div className="bkp-heatlabels">{labels.map((l) => <span key={l}>{l}</span>)}</div>
      <div className="bkp-heat" style={{ gridTemplateColumns: `repeat(${weeks}, var(--cell))` }}>
        {cells.map((c) => (
          <i key={c.date} className={`l${level(c.n)}${c.future ? ' is-future' : ''}`} style={{ gridColumn: c.w + 1, gridRow: c.d + 1 }} title={`${fmtDateStr(c.date, { weekday: 'short', day: 'numeric', month: 'short' })}: ${c.n} reservas`} />
        ))}
      </div>
      <div className="bkp-heatlegend"><span>Menos</span>{[0, 1, 2, 3, 4].map((l) => <i key={l} className={`bkp-heat-l l${l}`} />)}<span>Más</span></div>
    </div>
  );
}

export function HBars({ items, format = (v) => v, color = 'var(--bkp-accent)' }) {
  const max = Math.max(1, ...items.map((i) => i.value));
  return (
    <ul className="bkp-hbars">
      {items.map((it) => (
        <li key={it.label}>
          <div className="bkp-hbars__row"><span>{it.label}</span><strong>{format(it.value)}</strong></div>
          <div className="bkp-hbars__bar"><i style={{ width: `${(it.value / max) * 100}%`, background: it.color || color }} /></div>
          {it.sub ? <small>{it.sub}</small> : null}
        </li>
      ))}
    </ul>
  );
}
