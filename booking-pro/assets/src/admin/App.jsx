import { useState, useEffect } from './lib/wp';
import { BKP } from './lib/wp';
import { api } from './lib/api';
import { useRoute, navigate, applyTheme, toast } from './lib/store';
import { Icon, Toasts, ConfirmHost, Notice, Button, Avatar, cx } from './ui/kit';

import Dashboard from './pages/Dashboard';
import Bookings from './pages/Bookings';
import CalendarPage from './pages/Calendar';
import Services from './pages/Services';
import Professionals from './pages/Professionals';
import Branches from './pages/Branches';
import Customers from './pages/Customers';
import Payments from './pages/Payments';
import Coupons from './pages/Coupons';
import Automations from './pages/Automations';
import Integrations from './pages/Integrations';
import Reports from './pages/Reports';
import SettingsPage from './pages/Settings';
import Setup from './pages/Setup';

const PAGES = {
  dashboard: Dashboard,
  bookings: Bookings,
  calendar: CalendarPage,
  services: Services,
  professionals: Professionals,
  branches: Branches,
  customers: Customers,
  payments: Payments,
  coupons: Coupons,
  automations: Automations,
  integrations: Integrations,
  reports: Reports,
  settings: SettingsPage,
  setup: Setup,
};

const NAV = ['dashboard', 'bookings', 'calendar', 'services', 'professionals', 'branches', 'customers', 'payments', 'coupons', 'automations', 'integrations', 'reports', 'settings'];

function Sidebar({ route, open, onClose, pending, setup }) {
  return (
    <aside className={cx('bkp-sidebar', open && 'is-open')} aria-label="Navegación principal">
      <div className="bkp-brand">
        <span className="bkp-brand__logo"><Icon name="logo" size={20} /></span>
        <div><b>Booking Pro</b><small>{BKP.siteName}</small></div>
      </div>
      <nav className="bkp-nav">
        {NAV.filter((r) => BKP.sections[r] && BKP.sections[r].allowed).map((r) => (
          <a
            key={r}
            href={BKP.sections[r].url}
            className={cx('bkp-nav__item', route === r && 'is-active')}
            aria-current={route === r ? 'page' : undefined}
            title={BKP.sections[r].title}
            onClick={(e) => { if (e.metaKey || e.ctrlKey) return; e.preventDefault(); onClose(); navigate(r); }}
          >
            <Icon name={r} size={19} />
            <span>{BKP.sections[r].title}</span>
            {r === 'bookings' && pending > 0 ? <em className="bkp-nav__badge">{pending}</em> : null}
          </a>
        ))}
      </nav>
      {setup && !setup.completed && !setup.dismissed ? (
        <div className="bkp-sidebar__foot">
          <button className="bkp-setupcard" onClick={() => { onClose(); navigate('setup'); }} title="Asistente de configuración">
            <b>Configuración {setup.percent}%</b>
            <small>{setup.done} de {setup.total} pasos listos</small>
            <div className="bkp-progress"><i style={{ width: `${setup.percent}%` }} /></div>
          </button>
        </div>
      ) : null}
    </aside>
  );
}

function UserAvatar() {
  const [bad, setBad] = useState(false);
  if (bad || !BKP.user.avatar) return <Avatar name={BKP.user.name} size={30} />;
  return <img src={BKP.user.avatar} alt="" width="30" height="30" onError={() => setBad(true)} />;
}

function Topbar({ route, theme, setTheme, onMenu }) {
  const title = (BKP.sections[route] && BKP.sections[route].title) || 'Asistente';
  const [q, setQ] = useState('');
  return (
    <header className="bkp-topbar">
      <button className="bkp-iconbtn bkp-menu-toggle" onClick={onMenu} aria-label="Abrir menú"><Icon name="menu" size={20} /></button>
      <div className="bkp-topbar__title">Booking Pro / <b>{title}</b></div>
      <div className="bkp-topbar__space" />
      {BKP.caps.bkp_manage_bookings || BKP.caps.bkp_view_all_bookings ? (
        <form className="bkp-topbar__search" onSubmit={(e) => { e.preventDefault(); if (q.trim()) { navigate('bookings', { search: q.trim() }); setQ(''); } }} role="search">
          <span className="bkp-input-wrap">
            <Icon name="search" size={17} />
            <input className="bkp-input bkp-input--icon" placeholder="Buscar reserva, cliente o código…" value={q} onChange={(e) => setQ(e.target.value)} aria-label="Buscar" />
          </span>
        </form>
      ) : null}
      <button className="bkp-iconbtn" onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')} aria-label={theme === 'dark' ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro'} title={theme === 'dark' ? 'Modo claro' : 'Modo oscuro'}>
        <Icon name={theme === 'dark' ? 'sun' : 'moon'} size={19} />
      </button>
      <div className="bkp-userchip"><UserAvatar /><span>{BKP.user.name}</span></div>
    </header>
  );
}

function resolveTheme(t) {
  if (t === 'light' || t === 'dark') return t;
  return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

export default function App() {
  const { route } = useRoute();
  const [theme, setThemeState] = useState(() => {
    try { return localStorage.getItem('bkp_theme') || resolveTheme(BKP.theme); } catch (e) { return resolveTheme(BKP.theme); }
  });
  const [menu, setMenu] = useState(false);
  const [pending, setPending] = useState(0);
  const [setup, setSetup] = useState(null);

  const setTheme = (t) => { setThemeState(t); try { localStorage.setItem('bkp_theme', t); } catch (e) { /* sin almacenamiento */ } };
  useEffect(() => { applyTheme(theme); }, [theme]);

  useEffect(() => {
    if (BKP.caps.bkp_manage_bookings) api.list('/bookings', { status: 'pending', per_page: 1 }).then((r) => setPending(r.total)).catch(() => {});
    if (BKP.caps.bkp_manage_services) api.get('/setup').then(setSetup).catch(() => {});
  }, [route]);

  const Page = PAGES[route] || Dashboard;
  const allowed = route === 'setup' ? BKP.caps.bkp_manage_services : !BKP.sections[route] || BKP.sections[route].allowed;

  return (
    <>
      <div className="bkp-shell">
        <Sidebar route={route} open={menu} onClose={() => setMenu(false)} pending={pending} setup={setup} />
        {menu ? <div className="bkp-scrim" onClick={() => setMenu(false)} /> : null}
        <div className="bkp-main">
          <Topbar route={route} theme={theme} setTheme={setTheme} onMenu={() => setMenu(!menu)} />
          <main className="bkp-page" key={route}>
            {allowed ? <Page onSetupChange={setSetup} /> : <Notice tone="danger" title="Sin acceso">No tienes permiso para ver esta sección.</Notice>}
          </main>
        </div>
      </div>
      <Toasts />
      <ConfirmHost />
    </>
  );
}
