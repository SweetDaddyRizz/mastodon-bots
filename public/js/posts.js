// Post cards: a click anywhere on a card that isn't a link or control opens
// the post, the same place its time links to. Selecting text doesn't count,
// and Ctrl/Cmd-click opens it in a new tab like a link would. The avatar
// goes where the author's name links; it isn't a link itself, because iOS
// VoiceOver lands on links even when they are hidden from it.
//
// The listener sits on each card rather than the document: browsers only
// tell screen readers that text is clickable when an element around it
// listens, so Enter on the post text in browse mode reaches it.
//
// Posts behind a content warning arrive in a <details>, which works without
// script. VoiceOver can skip those, so here each becomes a button that shows
// and hides a plain block.
(function () {
  function open(e) {
    if (e.button !== 0) return;
    var card = e.currentTarget;
    if (e.target.closest('a, button, input, label, summary, video, audio')) return;
    var selection = window.getSelection && window.getSelection();
    if (selection && !selection.isCollapsed && card.contains(selection.anchorNode)) return;

    var byline = e.target.closest('.post-avatar') && card.querySelector('a.post-byline');
    var url = byline ? byline.href : card.getAttribute('data-post-url');
    if (e.ctrlKey || e.metaKey) {
      window.open(url, '_blank', 'noopener');
    } else {
      location.href = url;
    }
  }

  var cards = document.querySelectorAll('[data-post-url]');
  for (var i = 0; i < cards.length; i++) cards[i].addEventListener('click', open);

  function useButton(details) {
    var summary = details.querySelector('summary');
    var button = document.createElement('button');
    var body = document.createElement('div');
    button.type = 'button';
    button.className = summary.className;
    button.lang = summary.lang;

    function show(shown) {
      body.hidden = !shown;
      button.setAttribute('aria-expanded', String(shown));
    }
    button.textContent = summary.textContent;
    button.addEventListener('click', function () { show(body.hidden); });
    show(details.open);

    summary.remove();
    while (details.firstChild) body.appendChild(details.firstChild);
    var wrapper = document.createElement('div');
    wrapper.className = details.className;
    wrapper.appendChild(button);
    wrapper.appendChild(body);
    details.replaceWith(wrapper);
  }

  document.querySelectorAll('details.cw-details').forEach(useButton);
})();
