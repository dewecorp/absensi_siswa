/*
 * SIMAD - perilaku pilihan tema warna.
 * Preferensi disimpan di localStorage per browser/pengguna.
 */
(function () {
  'use strict';

  var STORAGE_KEY = 'simad_theme';
  var DEFAULT_THEME = 'biru';
  var THEMES = ['biru', 'hijau', 'tosca', 'ungu', 'oranye', 'merah', 'samudra', 'senja', 'aurora'];

  function isEnabled() {
    return document.documentElement.getAttribute('data-simad-theme-feature') !== 'off';
  }

  function normalize(theme) {
    return THEMES.indexOf(theme) !== -1 ? theme : DEFAULT_THEME;
  }

  function readStoredTheme() {
    try {
      return normalize(window.localStorage.getItem(STORAGE_KEY));
    } catch (e) {
      return DEFAULT_THEME;
    }
  }

  function updateControls(theme) {
    var buttons = document.querySelectorAll('[data-simad-theme-choice]');
    Array.prototype.forEach.call(buttons, function (button) {
      var choice = button.getAttribute('data-simad-theme-choice');
      var active = choice === theme;
      button.classList.toggle('is-active', active);
      button.setAttribute('aria-pressed', active ? 'true' : 'false');
      var check = button.querySelector('.simad-theme-check');
      if (check) check.style.visibility = active ? 'visible' : 'hidden';
    });
  }

  function applyTheme(theme, persist) {
    if (!isEnabled()) {
      theme = DEFAULT_THEME;
      persist = false;
    } else {
      theme = normalize(theme);
    }
    document.documentElement.setAttribute('data-simad-theme', theme);

    if (persist) {
      try {
        window.localStorage.setItem(STORAGE_KEY, theme);
      } catch (e) {}
    }

    updateControls(theme);
    return theme;
  }

  function resetTheme() {
    if (!isEnabled()) {
      return applyTheme(DEFAULT_THEME, false);
    }
    try {
      window.localStorage.removeItem(STORAGE_KEY);
    } catch (e) {}
    return applyTheme(DEFAULT_THEME, false);
  }

  window.simadApplyTheme = applyTheme;
  window.simadResetTheme = resetTheme;
  window.simadGetTheme = function () {
    return normalize(document.documentElement.getAttribute('data-simad-theme'));
  };

  // Capture phase: cegah dropdown Bootstrap menutup sebelum pilihan diterapkan.
  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('[data-simad-theme-choice]') : null;
    if (!button || !isEnabled()) return;

    event.preventDefault();
    event.stopPropagation();

    var choice = button.getAttribute('data-simad-theme-choice');
    if (choice === 'reset') {
      resetTheme();
    } else {
      applyTheme(choice, true);
    }
  }, true);

  document.addEventListener('DOMContentLoaded', function () {
    applyTheme(readStoredTheme(), false);
  });

  window.addEventListener('storage', function (event) {
    if (event.key !== STORAGE_KEY) return;
    applyTheme(normalize(event.newValue), false);
  });
})();
