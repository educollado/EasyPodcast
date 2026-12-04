(function () {
  'use strict';

  // La lista funciona como contenido legible sin JavaScript; este manejador
  // añade únicamente el salto temporal y arranca la reproducción.
  document.addEventListener('DOMContentLoaded', function () {
    var player = document.getElementById('episode-player');
    if (!player) {
      return;
    }
    var buttons = Array.from(document.querySelectorAll('[data-chapter-time]'));

    function updateActiveChapter() {
      var activeIndex = -1;
      buttons.forEach(function (button, index) {
        if (Number(button.getAttribute('data-chapter-time')) <= player.currentTime) {
          activeIndex = index;
        }
      });
      buttons.forEach(function (button, index) {
        var item = button.closest('[data-chapter-item]');
        var active = index === activeIndex;
        if (item) {
          item.classList.toggle('is-active', active);
        }
        if (active) {
          button.setAttribute('aria-current', 'true');
        } else {
          button.removeAttribute('aria-current');
        }
      });
    }

    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        var seconds = Number(button.getAttribute('data-chapter-time'));
        if (!Number.isFinite(seconds) || seconds < 0) {
          return;
        }
        player.currentTime = seconds;
        var playback = player.play();
        if (playback && typeof playback.catch === 'function') {
          playback.catch(function () { /* El navegador puede exigir interacción adicional. */ });
        }
        player.focus();
        updateActiveChapter();
      });
    });
    player.addEventListener('timeupdate', updateActiveChapter);
    player.addEventListener('seeked', updateActiveChapter);
    player.addEventListener('loadedmetadata', updateActiveChapter);
    updateActiveChapter();
  });
}());
