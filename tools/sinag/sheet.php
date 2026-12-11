<?php
/*
 * A contact sheet of Sinag (#220) to check by eye: the plain Sinag and every exported season, each face, at 72 px and
 * 40 px, light and dark, from modules/templates/views/sinag.php itself. Writes a page that reads public/ by file://.
 *   php tools/sinag/sheet.php > sheet.html     then a headless Chrome takes its picture (tools/sinag/shot.cjs)
 * Args: [slug ...] only those seasons (default: all); "plain" is the plain Sinag.
 */
$repo = dirname(__DIR__, 2);
define('BASE_URL', 'file://' . $repo . '/public/');
define('APPPATH', $repo . '/');
require $repo . '/core/autoload.php';
$all = array_merge(['plain'], array_keys(\Radiance\SinagSeason::config()['seasons'] ?? []));
$only = array_slice($argv, 1);
$list = $only === [] ? $all : array_values(array_intersect($all, $only));
$faces = ['', 'success', 'info', 'warning', 'danger'];
?><!doctype html>
<html id="rpos" lang="en"><head><meta charset="utf-8"><title>Sinag</title>
<link rel="stylesheet" href="<?php echo rpos_asset('css/rpos-sinag.css'); ?>">
<style>
body { margin: 0; font: 12px/1.2 system-ui, sans-serif; background: #fff; }
.row { display: flex; align-items: center; gap: 22px; padding: 14px 18px; border-bottom: 1px solid #e2e8f0; }
.row.dark { background: #0f172a; color: #cbd5e1; }
.row b { width: 150px; flex: none; }
.cell { display: flex; flex-direction: column; align-items: center; gap: 8px; }
</style></head><body>
<?php foreach ($list as $slug) : foreach (['light', 'dark'] as $mode) : ?>
<div class="row <?php echo $mode; ?>"><b><?php echo htmlspecialchars($slug . ' · ' . $mode); ?></b>
<?php foreach ([72, 40] as $size) : foreach ($faces as $face) : ?>
  <div class="cell"><?php $rpos_sinag = ['face' => $face, 'size' => $size, 'season' => $slug === 'plain' ? 'off' : $slug]; require $repo . '/modules/templates/views/sinag.php'; ?><small><?php echo $face === '' ? 'as drawn' : $face; ?></small></div>
<?php endforeach; endforeach; ?>
</div>
<?php endforeach; endforeach; ?>
</body></html>
