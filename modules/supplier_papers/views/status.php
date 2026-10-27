<?php
/*
 * A paper's match, as a chip and the receivings it found (#140): $rpos_r (Supplier_papers::rows' row). Included by
 * page.php and show.php.
 */
use Radiance\Lang;

$rpos_how = $rpos_r['paper']['kind'] === 'statement'
    ? ($rpos_r['lines_n'] === 0 ? Lang::line('rpos_papers_status_statement') : Lang::line('rpos_papers_status_lines', (string) $rpos_r['lines_matched'], (string) $rpos_r['lines_n']))
    : Lang::line('rpos_papers_status_' . ($rpos_r['status'] === 'missing' ? 'missing' : 'how_' . $rpos_r['how']));
?>
<span class="rpos-papers-chip is-<?php echo rpos_e($rpos_r['status']); ?>"><?php echo rpos_e($rpos_how); ?></span>
<?php foreach (array_slice($rpos_r['receivings'], 0, 6) as $rpos_rid) : ?>
    <a class="rpos-papers-recv" href="<?php echo rpos_e(rpos_url('receivings/receipt/' . (int) $rpos_rid)); ?>">RECV <?php echo (int) $rpos_rid; ?></a>
<?php endforeach; ?>
<?php if (count($rpos_r['receivings']) > 6) : ?><span class="rpos-papers-soft">+<?php echo count($rpos_r['receivings']) - 6; ?></span><?php endif; ?>
