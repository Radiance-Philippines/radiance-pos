<?php
/*
 * The NTE to print, or save as PDF from the print window (#132, Nte::make as=print): a page of its own, Letter, serif,
 * as a letter is; the bar on top (Print, Back, and that it is a draft to review) is not printed. $doc
 */
$rpos_e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?><!doctype html>
<html lang="<?php echo $doc['lang'] === 'tl' ? 'fil' : 'en'; ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo $rpos_e($doc['title'] . ' · ' . $doc['heads'][1][1]); ?></title>
<style>
    @page { size: letter; margin: 1in; }
    html { background: #e7e5e4; }
    body { margin: 0; color: #111; font: 12pt/1.5 "Times New Roman", Times, serif; }
    .bar { position: sticky; top: 0; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 10px 16px; font: 14px/1.4 "Segoe UI", Roboto, Arial, sans-serif; color: #44403c; background: #fafaf9; border-bottom: 1px solid #d6d3d1; }
    .bar button { min-height: 40px; padding: 0 16px; font: inherit; font-weight: 600; color: #fff; background: #0369a1; border: 0; border-radius: 10px; cursor: pointer; }
    .bar button.back { color: #0c4a6e; background: #e0f2fe; }
    .bar span { flex: 1 1 260px; color: #92400e; }
    .paper { box-sizing: border-box; max-width: 8.5in; min-height: 11in; margin: 16px auto; padding: 1in; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .18); }
    .company { margin: 0; text-align: center; font-weight: 700; font-size: 14pt; }
    .address { margin: 0; text-align: center; white-space: pre-line; }
    h1 { margin: 24px 0 16px; text-align: center; font-size: 13pt; letter-spacing: .02em; }
    .heads { margin: 0 0 16px; border-collapse: collapse; }
    .heads th { padding: 1px 16px 1px 0; text-align: left; vertical-align: top; white-space: nowrap; }
    .heads td { padding: 1px 0; }
    p { margin: 0 0 10px; text-align: justify; }
    ol { margin: 0 0 12px; padding-left: 28px; }
    ol li { margin: 0 0 6px; text-align: justify; }
    .sign { margin-top: 40px; }
    .sign .line { width: 3in; border-top: 1px solid #111; margin-bottom: 2px; }
    .received { margin-top: 32px; }
    .received p { margin: 0 0 14px; }
    @media print { html { background: #fff; } .bar { display: none; } .paper { margin: 0; padding: 0; max-width: none; min-height: 0; box-shadow: none; } }
    @media screen and (max-width: 700px) { .paper { padding: 24px 18px; min-height: 0; margin: 8px; } }
</style>
</head>
<body>
<div class="bar">
    <?php /* each button its icon (#179), drawn inline: this paper loads no icon stylesheet (Lucide printer, arrow-left) */ ?>
    <button type="button" onclick="window.print()"><svg class="rpos-print-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align: -3px; margin-right: 6px"><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/></svg><?php echo rpos_t('rpos_nte_print'); ?></button>
    <button type="button" class="back" onclick="history.back()"><svg class="rpos-print-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align: -3px; margin-right: 6px"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg><?php echo rpos_t('rpos_nte_back'); ?></button>
    <span><?php echo rpos_t('rpos_nte_draft_note'); ?></span>
</div>
<main class="paper" data-rpos-nte-paper>
    <p class="company"><?php echo $rpos_e($doc['company']); ?></p>
    <?php if ($doc['address'] !== '') : ?><p class="address"><?php echo $rpos_e($doc['address']); ?></p><?php endif; ?>
    <h1><?php echo $rpos_e($doc['title']); ?></h1>
    <table class="heads">
        <?php foreach ($doc['heads'] as [$rpos_label, $rpos_value]) : ?>
        <tr><th scope="row"><?php echo $rpos_e($rpos_label); ?>:</th><td><?php echo $rpos_e($rpos_value); ?></td></tr>
        <?php endforeach; ?>
    </table>
    <p><?php echo $rpos_e($doc['intro']); ?></p>
    <ol>
        <?php foreach ($doc['facts'] as $rpos_fact) : ?><li><?php echo $rpos_e($rpos_fact); ?></li><?php endforeach; ?>
    </ol>
    <?php foreach ($doc['paragraphs'] as $rpos_p) : ?><p><?php echo $rpos_e($rpos_p); ?></p><?php endforeach; ?>
    <div class="sign">
        <div class="line"></div>
        <strong><?php echo $rpos_e($doc['signer']); ?></strong><br>
        <?php echo $rpos_e($doc['signer_position']); ?>
    </div>
    <div class="received">
        <p><strong><?php echo $rpos_e($doc['received_label']); ?></strong></p>
        <?php foreach ($doc['received_lines'] as $rpos_l) : ?><p><?php echo $rpos_e($rpos_l); ?>: ______________________________</p><?php endforeach; ?>
    </div>
</main>
</body>
</html>
