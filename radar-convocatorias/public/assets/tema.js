// Aplica el tema guardado antes de pintar (evita parpadeo). Se carga sin defer.
(function () {
  try {
    var t = localStorage.getItem('radar-tema');
    if (t) document.documentElement.dataset.tema = t;
  } catch (e) {}
})();
