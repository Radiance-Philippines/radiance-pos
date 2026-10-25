<?php /* The aurora footer with the brand once (RadOSPOS partial/footer.php, owner 2026-10-21); the brand at the bottom left with a bigger sun that looks at the mouse (owner, 2026-10-24). */ ?>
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
                <?php /* the sun drawn inline (images/sinag.svg) so its face can look at the mouse (public/js/rpos-footer.js) */ ?>
                <svg class="radiance-brand-sinag" data-rpos-sinag viewBox="0 0 80 80" width="80" height="80" aria-hidden="true" focusable="false">
                    <defs>
                        <radialGradient id="rpos-sinag-sh"><stop offset="0" stop-color="#FFAE63" stop-opacity="0.55"/><stop offset="1" stop-color="#FFAE63" stop-opacity="0"/></radialGradient>
                        <radialGradient id="rpos-sinag-sc" cx="0.38" cy="0.34" r="0.75"><stop offset="0" stop-color="#FFFBEF"/><stop offset="0.45" stop-color="#FFD789"/><stop offset="1" stop-color="#F59A3E"/></radialGradient>
                        <linearGradient id="rpos-sinag-sr" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFE2A8" stop-opacity="0"/><stop offset="0.5" stop-color="#FFD38A"/><stop offset="1" stop-color="#FFE2A8" stop-opacity="0"/></linearGradient>
                    </defs>
                    <g class="rpos-sinag-body">
                        <circle cx="40" cy="40" r="39" fill="url(#rpos-sinag-sh)"/>
                        <g class="rpos-sinag-rays">
                            <path d="M40 3 L42.6 37.4 L77 40 L42.6 42.6 L40 77 L37.4 42.6 L3 40 L37.4 37.4 Z" fill="url(#rpos-sinag-sr)"/>
                            <path d="M40 14 L41.6 38.4 L66 40 L41.6 41.6 L40 66 L38.4 41.6 L14 40 L38.4 38.4 Z" fill="#FFE7B8" opacity="0.8" transform="rotate(45 40 40)"/>
                        </g>
                        <circle cx="40" cy="40" r="18" fill="url(#rpos-sinag-sc)"/>
                        <g class="rpos-sinag-face">
                            <g class="rpos-sinag-eyes">
                                <ellipse cx="33.2" cy="38.2" rx="2.7" ry="3.6" fill="#0C1D38"/>
                                <ellipse cx="46.8" cy="38.2" rx="2.7" ry="3.6" fill="#0C1D38"/>
                                <circle cx="34.1" cy="36.8" r="0.95" fill="#fff"/>
                                <circle cx="47.7" cy="36.8" r="0.95" fill="#fff"/>
                            </g>
                            <ellipse cx="29.4" cy="44.2" rx="2.7" ry="1.7" fill="#FF7E8A" opacity="0.45"/>
                            <ellipse cx="50.6" cy="44.2" rx="2.7" ry="1.7" fill="#FF7E8A" opacity="0.45"/>
                            <path d="M35.6 45.2 Q40 48.8 44.4 45.2" fill="none" stroke="#0C1D38" stroke-width="1.8" stroke-linecap="round"/>
                        </g>
                    </g>
                </svg>
                <span class="radiance-brand-name">
                    <span class="radiance-brand-title">Radiance Innovation Centers</span>
                    <span class="radiance-brand-sub">in the Philippines</span>
                </span>
            </span>
        </a>
        <p class="radiance-footer-text"><strong>&copy; <?php echo date('Y'); ?> · Radiance POS · V<?php echo rpos_e(explode('.', RPOS_VERSION)[0]); ?></strong><?php
        // the "BIR Compliant" badge (#100, Templates::bir_badge): earned, or "N to fix" for who may fix it
        if (!empty($rpos_bir_badge)) {
            \Radiance\Lang::load('rpos_setup');
            require_once dirname(__DIR__, 2) . '/config/lib/Form.php';
            echo ' ' . \RposConfig\Form::bir_badge($rpos_bir_badge['ok'], $rpos_bir_badge['count'], $rpos_bir_badge['href']);
        } ?></p>
    </div>
</div>
