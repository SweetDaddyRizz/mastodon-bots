// Post cards: a click anywhere on a card that isn't a link or control opens
// the post, the same place its time links to. Selecting text doesn't count,
// and Ctrl/Cmd-click opens it in a new tab like a link would.
(function () {
  document.addEventListener('click', function (e) {
    if (e.button !== 0 || !e.target.closest) return;
    var card = e.target.closest('[data-post-url]');
    if (!card) return;
    if (e.target.closest('a, button, input, label, summary, video, audio')) return;
    var selection = window.getSelection && window.getSelection();
    if (selection && !selection.isCollapsed && card.contains(selection.anchorNode)) return;

    var url = card.getAttribute('data-post-url');
    if (e.ctrlKey || e.metaKey) {
      window.open(url, '_blank', 'noopener');
    } else {
      location.href = url;
    }
  });
})();
