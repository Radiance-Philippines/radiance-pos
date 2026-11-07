// Basahin at i-Acknowledge ang abiso: a stock or price update on the Notice board (from Home), read and acknowledged (#146; Taglish or
// English; notices). Needs an update notice not acknowledged yet (a receiving that changes a cost or price makes one).
// #207 (#220): a notice about a place opens it
module.exports = {
    lead: { tl: 'Ang abiso ng pagbabago ng stock o presyo: basahin at pindutin ang Acknowledge.', en: 'A stock or price update notice: read it and press Acknowledge.' },
    async run(t) {
        const l = t.l;
        // before the title card (not in the video): a delivery received, so the newest notice is one still to acknowledge
        // (the seeded shop's receivings are acknowledged by their receiver as the days are lived, #220)
        await t.go('receivings');
        const page = t.page;
        await page.locator('#supplier').pressSequentially('Western Visayas', { delay: 30 });
        await page.locator('.rpos-suggest[data-for="supplier"] .rpos-suggest-item').first().click();
        await page.waitForSelector('#remove_supplier_button', { timeout: 10000 });
        await page.locator('#item').pressSequentially('Ascorbic Acid 500', { delay: 30 });
        await page.locator('.rpos-suggest[data-for="item"] .rpos-suggest-item').first().click();
        await page.waitForSelector('input[name="quantity"]', { timeout: 10000 });
        await page.locator('input[name="quantity"]').first().fill('12');
        await page.locator('input[name="quantity"]').first().press('Tab');
        await page.waitForTimeout(800);
        await page.fill('#recv_reference', 'DR-' + String(Date.now()).slice(-5));
        await page.click('#finish_receiving_button');
        await page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await page.waitForSelector('#rpos-tut-print-go', { timeout: 6000 }).then(() => page.click('#rpos-tut-print-go')).catch(() => {});
        await t.wait(800);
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
        // #207: a notice about a place (a phone waiting, a DR, a receiving, an item) has a button straight there
        // (the stock, price and receiving cards keep their own link, the title; the others a footer button)
        const go = t.page.locator('#rpos-dialog a.rpos-nc-go, #rpos-dialog .notice-item .tw-card-title a[href]').first();
        if (await go.count()) {
            await go.scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Ang abisong tungkol sa isang bagay ay may link na diretso roon.', 'A notice about something has a link that goes straight to it.'), 'info', { side: 'right', ms: 1800 });
            await t.point(go, { ms: 1500 });
            await t.unbox();
        }
        const ack = t.page.locator('#rpos-dialog .acknowledge-btn').first();
        if (await ack.count()) {
            await ack.scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Basahin ito, saka pindutin ang <b>Acknowledge</b>: nakatala na nabasa mo.', 'Read it, then press <b>Acknowledge</b>: it is kept that you read it.'), 'success', { side: 'right', ms: 1800 });
            await t.click(ack, { after: 1600 });
        }
        await t.end(l('Nabasa na ang abiso!', 'The notice is read!'));
    },
};
