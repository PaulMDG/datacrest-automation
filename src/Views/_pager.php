<?php
/**
 * Shared page bar for every list: "Showing 51–100 of 1,234" + First / ‹ / page numbers around the current one / › / Last.
 *
 * @var int   $total  rows in the whole list
 * @var int   $page   current page (1-based)
 * @var int   $per    rows per page
 * @var array $params the list's other query parameters (filters), kept on every link
 * @var string $key   query parameter for the page number (default "page")
 */
$per   = max(1, (int) ($per ?? 50));
$total = max(0, (int) ($total ?? 0));
$key   = (string) ($key ?? 'page');
$pages = max(1, (int) ceil($total / $per));
$page  = min(max(1, (int) ($page ?? 1)), $pages);
$keep  = array_filter((array) ($params ?? []), static fn ($v) => $v !== '' && $v !== null && $v !== 0 && $v !== false);
unset($keep[$key]);
$href  = static fn (int $p): string => '?' . http_build_query($keep + ($p > 1 ? [$key => $p] : []));
if ($total === 0) {
    return;
}
$from = ($page - 1) * $per + 1;
$to   = min($total, $page * $per);
$win  = range(max(1, $page - 3), min($pages, $page + 3));
?>
<div class="dc-pager clearfix" style="margin:6px 0 14px">
    <span class="small text-muted" style="display:inline-block;margin:6px 12px 6px 0">Showing <?= number_format($from) ?>–<?= number_format($to) ?> of <?= number_format($total) ?></span>
    <?php if ($pages > 1): ?>
    <ul class="pagination pagination-sm" style="margin:0;vertical-align:middle">
        <li class="<?= $page === 1 ? 'disabled' : '' ?>"><a href="<?= $page === 1 ? '#' : esc($href(1)) ?>" title="First page">&laquo;</a></li>
        <li class="<?= $page === 1 ? 'disabled' : '' ?>"><a href="<?= $page === 1 ? '#' : esc($href($page - 1)) ?>" title="Previous page">&lsaquo;</a></li>
        <?php if ($win[0] > 1): ?><li class="disabled"><span>…</span></li><?php endif ?>
        <?php foreach ($win as $p): ?>
            <li class="<?= $p === $page ? 'active' : '' ?>"><a href="<?= esc($href($p)) ?>"><?= number_format($p) ?></a></li>
        <?php endforeach ?>
        <?php if (end($win) < $pages): ?><li class="disabled"><span>…</span></li><?php endif ?>
        <li class="<?= $page === $pages ? 'disabled' : '' ?>"><a href="<?= $page === $pages ? '#' : esc($href($page + 1)) ?>" title="Next page">&rsaquo;</a></li>
        <li class="<?= $page === $pages ? 'disabled' : '' ?>"><a href="<?= $page === $pages ? '#' : esc($href($pages)) ?>" title="Last page (<?= number_format($pages) ?>)">&raquo;</a></li>
    </ul>
    <?php endif ?>
</div>
