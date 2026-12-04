import { startStimulusApp } from '@symfony/stimulus-bundle';

// Reachable for the browser console and the browser tests: whether a lazy controller has been
// loaded yet (window.Stimulus.router.modulesByIdentifier), see tests/Browser/support/app.mjs
window.Stimulus = startStimulusApp();
