// Isang backup ng shop ngayon: Settings > General > the backup button, a file to keep (#146; Taglish or English;
// config). The click downloads in the recording's browser only.
module.exports = {
    lead: { tl: 'Mag-download ng backup ng buong shop, isang file na itatago mo.', en: 'Download a backup of the whole shop: a file to keep.' },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/general');
        await t.title(l('Backup ng shop', "A backup of the shop"), l('Opisina · Mga setting · Pangkalahatan', 'Office · Configuration · General'));
        await t.say(l('Kusang nagba-backup ang Radiance gabi-gabi. Gusto mo ng sariling kopya? Nasa tab na <b>Pangkalahatan</b>.', 'Radiance backs up every night by itself. Want a copy of your own? It is on the <b>General</b> tab.'), 'info', { side: 'right', ms: 2200 });
        await t.page.locator('#backup_db').scrollIntoViewIfNeeded().catch(() => {});
        await t.wait(600);
        await t.say(l('Pindutin ang <b>Backup</b>: magda-download ang file ng buong shop.', 'Press <b>Backup</b>: the whole shop downloads as a file.'), 'info', { side: 'right' });
        const download = t.page.waitForEvent('download', { timeout: 20000 }).catch(() => null);
        await t.click('#backup_db', { after: 0 });
        await download;
        await t.wait(1200);
        await t.say(l('Itago ito sa ligtas na lugar: nasa file ang lahat ng benta, item at customer.', 'Keep it somewhere safe: it holds every sale, item and customer.'), 'warning', { side: 'right', ms: 1800 });
        await t.end(l('May sarili ka nang backup!', 'You have your own backup!'));
    },
};
