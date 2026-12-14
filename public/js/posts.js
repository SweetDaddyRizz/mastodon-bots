// Post cards: a click anywhere on a card that isn't a link or control opens
// the post, the same place its time links to. Selecting text doesn't count,
// and Ctrl/Cmd-click opens it in a new tab like a link would.
//
// The listener sits on each card rather than the document: browsers only
// tell screen readers that text is clickable when an element around it
// listens, so Enter on the post text in browse mode reaches it.
(function () {
  function open(e) {
    if (e.button !== 0) return;
    var card = e.currentTarget;
    if (e.target.closest('a, button, input, label, summary, video, audio')) return;
    var selection = window.getSelection && window.getSelection();
    if (selection && !selection.isCollapsed && card.contains(selection.anchorNode)) return;

    var url = card.getAttribute('data-post-url');
    if (e.ctrlKey || e.metaKey) {
      window.open(url, '_blank', 'noopener');
    } else {
      location.href = url;
    }
  }

  var cards = document.querySelectorAll('[data-post-url]');
  for (var i = 0; i < cards.length; i++) cards[i].addEventListener('click', open);
})();
