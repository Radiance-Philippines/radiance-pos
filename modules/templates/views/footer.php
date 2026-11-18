<?php /* The aurora footer with the brand once (owner 2026-10-21); the brand at the bottom left with a bigger sun that looks at the mouse (owner, 2026-10-24). */ ?>
<div id="footer" class="radiance-footer">
    <div class="radiance-aurora" aria-hidden="true">
        <span class="radiance-aurora-blob radiance-aurora-blob-1"></span>
        <span class="radiance-aurora-blob radiance-aurora-blob-2"></span>
        <span class="radiance-aurora-blob radiance-aurora-blob-3"></span>
        <?php /* each wave is two identical periods side by side in a 200%-wide layer that slides by half its
                 width, forever, so the light flows past with no seam; the second layer runs the other way */ ?>
        <div class="radiance-aurora-flow radiance-aurora-flow-1">
            <svg class="radiance-aurora-waves" viewBox="0 0 2880 160" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="radiance-aurora-a" x1="0" x2="1" y1="0" y2="0">
                        <stop offset="0" stop-color="#38bdf8"/><stop offset=".1667" stop-color="#2dd4bf"/><stop offset=".3333" stop-color="#818cf8"/>
                        <stop offset=".5" stop-color="#38bdf8"/><stop offset=".6667" stop-color="#2dd4bf"/><stop offset=".8333" stop-color="#818cf8"/><stop offset="1" stop-color="#38bdf8"/>
                    </linearGradient>
                </defs>
                <path class="radiance-aurora-wave radiance-aurora-wave-1" fill="url(#radiance-aurora-a)" d="M0,100 C160,70 320,60 480,80 C640,100 800,130 960,112 C1120,94 1280,130 1440,100 C1600,70 1760,60 1920,80 C2080,100 2240,130 2400,112 C2560,94 2720,130 2880,100 L2880,160 L0,160 Z"/>
            </svg>
        </div>
        <div class="radiance-aurora-flow radiance-aurora-flow-2">
            <svg class="radiance-aurora-waves" viewBox="0 0 2880 160" preserveAspectRatio="none">
                <defs>
                    <linearGradient id="radiance-aurora-b" x1="0" x2="1" y1="0" y2="0">
                        <stop offset="0" stop-color="#a78bfa"/><stop offset=".1667" stop-color="#38bdf8"/><stop offset=".3333" stop-color="#34d399"/>
                        <stop offset=".5" stop-color="#a78bfa"/><stop offset=".6667" stop-color="#38bdf8"/><stop offset=".8333" stop-color="#34d399"/><stop offset="1" stop-color="#a78bfa"/>
                    </linearGradient>
                </defs>
                <path class="radiance-aurora-wave radiance-aurora-wave-2" fill="url(#radiance-aurora-b)" d="M0,124 C200,104 400,100 600,118 C800,136 1000,146 1200,128 C1280,120.8 1360,132 1440,124 C1640,104 1840,100 2040,118 C2240,136 2440,146 2640,128 C2720,120.8 2800,132 2880,124 L2880,160 L0,160 Z"/>
            </svg>
        </div>
    </div>
    <div class="radiance-footer-body">
        <a class="radiance-footer-brand" href="https://radianceph.com/" target="_blank" rel="noopener">
            <span class="radiance-brand radiance-brand-inline radiance-brand-icon-sinag">
                <?php /* Sinag in layers (views/sinag.php, #220), in today's season; its eyes follow the mouse (ts/rpos-footer.ts) */
                $rpos_sinag = ['class' => 'radiance-brand-sinag', 'size' => 72, 'follow' => true];
                require __DIR__ . '/sinag.php'; ?>
                <span class="radiance-brand-name">
                    <span class="radiance-brand-title">Radiance Innovation Centers</span>
                    <span class="radiance-brand-sub">in the Philippines</span>
                </span>
            </span>
        </a>
        <p class="radiance-footer-text"><strong>&copy; <?php echo date('Y'); ?> · Radiance POS · V<?php echo rpos_e(explode('.', RPOS_VERSION)[0]); ?><?php
        // the release's version (radiance-flow#32, \Radiance\Release): "V3 · 2026.11.18.1"; an older release shows what it did
        $rpos_release_version = \Radiance\Release::version();
        if ($rpos_release_version !== null) {
            echo ' · ' . rpos_e($rpos_release_version);
        } ?></strong><?php
        // the "BIR Compliant" badge (#100, Templates::bir_badge): earned, or "N to fix" for who may fix it
        if (!empty($rpos_bir_badge)) {
            \Radiance\Lang::load('rpos_setup');
            require_once dirname(__DIR__, 2) . '/config/lib/Form.php';
            echo ' ' . \RposConfig\Form::bir_badge($rpos_bir_badge['ok'], $rpos_bir_badge['count'], $rpos_bir_badge['href']);
        }
        // the tutorials (#103): every one of the person's screens
        if (!empty($rpos_tutorials_any)) {
            \Radiance\Lang::load('rpos_tutorials');
            echo ' ' . (\Radiance\AcademyPass::on()
                ? \Radiance\AcademyPass::link('tutorials', rpos_icon('play') . rpos_t('rpos_tutorials_title'), 'rpos-tutorials-footer')
                : '<a class="rpos-tutorials-footer" href="' . rpos_e(rpos_url('tutorials')) . '">' . rpos_icon('play') . rpos_t('rpos_tutorials_title') . '</a>');
        }
        // Help / FAQ (#170): for everyone signed in, as the top bar's Help button
        if (!empty($_SESSION['rpos_person_id'])) {
            \Radiance\Lang::load('rpos_help');
            echo ' ' . (\Radiance\AcademyPass::on()
                ? \Radiance\AcademyPass::link('help', rpos_icon('question-sign') . rpos_t('rpos_help_title'), 'rpos-help-footer')
                : '<a class="rpos-help-footer" href="' . rpos_e(rpos_url('help')) . '">' . rpos_icon('question-sign') . rpos_t('rpos_help_title') . '</a>');
        } ?></p>
    </div>
</div>
