<?php /* The aurora footer with the brand once (RadOSPOS partial/footer.php, owner 2026-10-21). */ ?>
<div id="footer" class="radiance-footer">
    <div class="radiance-aurora" aria-hidden="true">
        <span class="radiance-aurora-blob radiance-aurora-blob-1"></span>
        <span class="radiance-aurora-blob radiance-aurora-blob-2"></span>
        <span class="radiance-aurora-blob radiance-aurora-blob-3"></span>
        <svg class="radiance-aurora-waves" viewBox="0 0 1440 160" preserveAspectRatio="none">
            <defs>
                <linearGradient id="radiance-aurora-a" x1="0" x2="1" y1="0" y2="0">
                    <stop offset="0" stop-color="#38bdf8"/><stop offset=".5" stop-color="#2dd4bf"/><stop offset="1" stop-color="#818cf8"/>
                </linearGradient>
                <linearGradient id="radiance-aurora-b" x1="0" x2="1" y1="0" y2="0">
                    <stop offset="0" stop-color="#a78bfa"/><stop offset=".5" stop-color="#38bdf8"/><stop offset="1" stop-color="#34d399"/>
                </linearGradient>
            </defs>
            <path class="radiance-aurora-wave radiance-aurora-wave-1" fill="url(#radiance-aurora-a)" d="M0,96 C180,56 360,136 540,104 C720,72 900,32 1080,64 C1260,96 1350,120 1440,100 L1440,160 L0,160 Z"/>
            <path class="radiance-aurora-wave radiance-aurora-wave-2" fill="url(#radiance-aurora-b)" d="M0,120 C200,88 400,152 600,124 C800,96 1000,72 1200,100 C1320,116 1380,128 1440,120 L1440,160 L0,160 Z"/>
        </svg>
    </div>
    <div class="radiance-footer-body">
        <a class="radiance-footer-brand" href="https://radianceph.com/" target="_blank" rel="noopener">
            <span class="radiance-brand radiance-brand-inline radiance-brand-icon-sinag">
                <img class="radiance-brand-sinag" src="<?php echo rpos_asset('images/sinag.svg'); ?>" alt="" width="80" height="80">
                <span class="radiance-brand-name">
                    <span class="radiance-brand-title">Radiance Innovation Centers</span>
                    <span class="radiance-brand-sub">in the Philippines</span>
                </span>
            </span>
        </a>
        <p class="radiance-footer-text"><strong>&copy; <?php echo date('Y'); ?> · Radiance POS · <?php echo rpos_e(RPOS_VERSION); ?></strong></p>
    </div>
</div>
