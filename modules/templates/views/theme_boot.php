<?php /* Dark mode, chosen before the page paints (storage key "radiance-mode"). Off until the person turns it on. */ ?>
<script>
(function () {
    try { if (localStorage.getItem('radiance-mode') === 'dark') { document.documentElement.setAttribute('data-mode', 'dark'); } } catch (e) {}
})();
</script>
