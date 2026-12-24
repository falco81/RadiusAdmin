// Runs before the first paint, so a dark page never flashes white.
try { document.documentElement.dataset.theme = localStorage.getItem('rd-theme') || 'dark'; } catch (e) { /* storage blocked */ }
