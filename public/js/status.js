// Post page: when the opened post is a reply, earlier posts in its thread sit
// above it, so bring it into view (unless the visitor came for a #fragment or
// has already scrolled). The post's address selects itself on focus, ready to
// copy into another server's search.
(function () {
  var focus = document.querySelector('.post-card--focus');
  if (focus && focus.previousElementSibling && !location.hash && window.scrollY === 0) {
    focus.scrollIntoView({block: 'start'});
  }

  document.addEventListener('focusin', function (e) {
    if (e.target.matches && e.target.matches('[data-select-on-focus]')) e.target.select();
  });
})();
