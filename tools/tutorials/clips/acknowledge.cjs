// Basahin at i-Acknowledge ang abiso: a stock or price update on the Notice board (from Home), read and acknowledged (#146; Taglish or
// English; notices). Needs an update notice not acknowledged yet (a receiving that changes a cost or price makes one).
module.exports = {
    lead: { tl: 'Ang abiso ng pagbabago ng stock o presyo: basahin at pindutin ang Acknowledge.', en: 'A stock or price update notice: read it and press Acknowledge.' },
    async run(t) {
        const l = t.l;
        await t.go('home');
        await t.page.waitForSelector('.rpos-home-panel-notices[aria-busy="true"]', { state: 'detached', timeout: 15000 }).catch(() => {});
        await t.wait(800);
        await t.title(l('Ang abiso sa Home', 'A notice on Home'), l('Home · Mga abiso · Acknowledge', 'Home · Notices · Acknowledge'));
        await t.say(l('Kapag may nagbago sa stock o presyo, may <b>abiso</b> sa Home para sa lahat.', 'When a stock or price changes, a <b>notice</b> shows on Home for everyone.'), 'info', { side: 'right', ms: 1800 });
        await t.point('.rpos-home-panel-notices', { ms: 1300 });
        await t.unbox();
        await t.say(l('Buksan ang <b>Notice board</b>.', 'Open the <b>Notice board</b>.'), 'info', { side: 'right' });
        await t.click(t.page.locator('a.modal-dlg[hx-get$="home/notice"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #notice_list', { timeout: 10000 });
        await t.wait(1000);
        const ack = t.page.locator('#rpos-dialog .acknowledge-btn').first();
        if (await ack.count()) {
            await ack.scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Basahin ito, saka pindutin ang <b>Acknowledge</b>: nakatala na nabasa mo.', 'Read it, then press <b>Acknowledge</b>: it is kept that you read it.'), 'success', { side: 'right', ms: 1800 });
            await t.click(ack, { after: 1600 });
        }
        await t.end(l('Nabasa na ang abiso!', 'The notice is read!'));
    },
};
