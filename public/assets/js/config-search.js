/* Storefront Config: live search over key + JSON value. Debounced; the latest request wins; no page reload. */
(function ($) {
  var $in = $('#cfgSearch'), $tbl = $('#cfgTable'), $rows = $('#cfgRows'), timer = null, xhr = null;
  if (!$in.length) return;

  function load() {
    var q = $.trim($in.val());
    if (xhr) xhr.abort();
    $tbl.addClass('loading');
    xhr = $.ajax({ url: $tbl.data('url'), data: { q: q, partial: 1 }, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .done(function (html) {
        $rows.html(html);
        try { history.replaceState(null, '', q ? '?q=' + encodeURIComponent(q) : location.pathname); } catch (e) {}
      })
      .fail(function (x, status) {
        if (status === 'abort') return;
        $rows.html('<tr><td colspan="5" class="text-center text-danger py-4">Search failed. Please try again.</td></tr>');
      })
      .always(function (x, status) { if (status !== 'abort') $tbl.removeClass('loading'); });
  }

  $in.on('input search', function () { clearTimeout(timer); timer = setTimeout(load, 250); });
})(jQuery);
