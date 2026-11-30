import './admin.css';
import { createRoot, render } from './lib/wp';
import App from './App';

const mount = document.getElementById('bkp-admin-root');
if (mount) {
  mount.classList.add('bkp-app');
  mount.innerHTML = '';
  if (createRoot) createRoot(mount).render(<App />);
  else render(<App />, mount);
}
