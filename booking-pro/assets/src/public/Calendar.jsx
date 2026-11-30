import { dayLabel, ymd, todayIn } from './util';

const DOW = ['L', 'M', 'X', 'J', 'V', 'S', 'D'];

/** Calendario mensual con puntos de disponibilidad. days: { 'YYYY-MM-DD': slots[] } */
export default function Calendar({ year, month, days, loading, selected, onSelect, onMonth, tz }) {
  const first = new Date(Date.UTC(year, month - 1, 1));
  const lead = (first.getUTCDay() + 6) % 7;
  const total = new Date(Date.UTC(year, month, 0)).getUTCDate();
  const today = todayIn(tz);
  const cells = [];
  for (let i = 0; i < lead; i++) cells.push(null);
  for (let d = 1; d <= total; d++) cells.push(ymd(year, month, d));
  const curMonth = today.slice(0, 7);
  const thisMonth = `${year}-${String(month).padStart(2, '0')}`;
  const title = new Intl.DateTimeFormat('es-CL', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(first);

  return (
    <div className="bkp-cal" aria-busy={loading ? 'true' : 'false'}>
      <div className="bkp-cal__nav">
        <button type="button" className="bkp-iconbtn" onClick={() => onMonth(-1)} disabled={thisMonth <= curMonth} aria-label="Mes anterior">‹</button>
        <strong>{title}</strong>
        <button type="button" className="bkp-iconbtn" onClick={() => onMonth(1)} aria-label="Mes siguiente">›</button>
      </div>
      <div className="bkp-cal__grid" role="grid">
        {DOW.map((d) => <span key={d} className="bkp-cal__dow" role="columnheader">{d}</span>)}
        {cells.map((date, i) => {
          if (!date) return <span key={'e' + i} />;
          const slots = days[date];
          const has = !!(slots && slots.length);
          const past = date < today;
          const sel = date === selected;
          return (
            <button
              key={date}
              type="button"
              role="gridcell"
              className={'bkp-cal__day' + (has ? ' has' : '') + (sel ? ' is-sel' : '') + (date === today ? ' is-today' : '')}
              disabled={past || (!has && !loading && false)}
              onClick={() => onSelect(date)}
              aria-label={`${dayLabel(date)}${has ? `, ${slots.length} horarios` : ', sin horarios'}`}
              aria-pressed={sel}
            >
              <span>{Number(date.slice(8))}</span>
              {has ? <i aria-hidden="true" /> : null}
            </button>
          );
        })}
      </div>
      <div className="bkp-cal__legend"><i /> Días con horarios disponibles</div>
    </div>
  );
}
