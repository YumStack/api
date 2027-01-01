/**
 * Last-resort UI when the Vue application cannot mount or a route chunk fails.
 * Never removes cookies, storage, or any user data on its own.
 */

const CHUNK_FAILURE = /Failed to fetch dynamically imported module|Importing a module script failed|Loading chunk .* failed|ChunkLoadError/i;

let shown = false;

export function resetStartupFailure() {
  shown = false;
}

export function describeError(value) {
  if (!value) return '';
  if (typeof value === 'string') return value;
  if (value instanceof Error) return value.message || String(value);
  if (typeof value === 'object' && typeof value.message === 'string') return value.message;
  return String(value);
}

export function isChunkFailure(value) {
  return CHUNK_FAILURE.test(describeError(value));
}

export function showStartupFailure(error) {
  if (typeof document === 'undefined' || shown) return;
  const root = document.getElementById('app');
  if (!root) return;
  shown = true;

  const detail = describeError(error);
  root.replaceChildren();

  const shell = document.createElement('div');
  shell.className = 'yeha-boot';

  const card = document.createElement('div');
  card.className = 'yeha-boot-card yeha-boot-error';
  card.setAttribute('role', 'alert');

  const heading = document.createElement('strong');
  heading.textContent = 'Yeha Transport could not start';

  const message = document.createElement('span');
  message.textContent =
    'The dashboard failed to load. Reload to try again; if it keeps happening, clear this site’s cached data in your browser and sign in again.';

  const retry = document.createElement('button');
  retry.type = 'button';
  retry.className = 'yeha-boot-retry';
  retry.textContent = 'Reload page';
  retry.addEventListener('click', () => window.location.reload());

  card.append(heading, message, retry);

  if (detail) {
    const info = document.createElement('details');
    const summary = document.createElement('summary');
    summary.textContent = 'Technical details';
    const code = document.createElement('code');
    code.textContent = detail.slice(0, 1000);
    info.append(summary, code);
    card.append(info);
  }

  shell.append(card);
  root.append(shell);
}

export function installStartupErrorHandlers(isMounted) {
  if (typeof window === 'undefined') return;

  window.addEventListener('error', (event) => {
    const target = event.target;
    const isAsset =
      target &&
      (target.tagName === 'SCRIPT' || target.tagName === 'LINK');
    const reason = isAsset
      ? `Failed to load ${target.tagName.toLowerCase()}: ${target.src || target.href || 'unknown'}`
      : event.error || event.message;

    if (!isMounted() || isAsset || isChunkFailure(reason)) {
      showStartupFailure(reason);
    }
  });

  window.addEventListener('unhandledrejection', (event) => {
    if (!isMounted() || isChunkFailure(event.reason)) {
      showStartupFailure(event.reason);
    }
  });
}
