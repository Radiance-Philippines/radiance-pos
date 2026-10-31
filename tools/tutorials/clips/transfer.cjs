// Ilipat ang stock sa ibang branch: Receivings in Requisition mode, from one branch to the other, the items and how
// many, Finish (one goes down, the other up) (#146; Taglish or English; receivings at both branches). Recorded on a
// tutorial shop with two branches (tutorial3, tutorial-en3).
module.exports = {
    lead: { tl: 'Ilipat ang stock mula sa isang branch papunta sa isa pa.', en: 'Move stock from one branch to another.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        const second = t.value("SELECT location_id FROM stock_locations WHERE deleted = 0 ORDER BY location_id DESC LIMIT 1");
        const first = t.value("SELECT location_id FROM stock_locations WHERE deleted = 0 ORDER BY location_id LIMIT 1");
        if (!second || second === first) { throw new Error('the tutorial shop has one branch: record on tutorial3 / tutorial-en3'); }
        await t.go('receivings');
        await t.title(l('Ilipat sa ibang branch', 'Moving stock to another branch'), l('Receiving · Requisition (transfer ng stock)', 'Receiving · Branch transfer'));
        await t.say(l('Sa <b>Receiving</b>, piliin ang <b>Requisition (transfer ng stock)</b> sa mode.', 'In <b>Receiving</b>, choose <b>Branch transfer</b> as the mode.'), 'info', { side: 'left' });
        await t.choose('#rpos-mode', 'requisition', { after: 1200 });
        await t.page.waitForSelector('#rpos-stock-destination', { state: 'attached', timeout: 10000 });
        await t.say(l('Saan manggagaling ang stock, at saan ito pupunta.', 'Where the stock comes from, and where it goes.'), 'info', { side: 'left' });
        await t.choose('#rpos-stock-source', String(first), { after: 700 });
        await t.choose('#rpos-stock-destination', String(second), { after: 900 });
        await t.say(l('I-type o i-scan ang item, at kung ilan ang ililipat.', 'Type or scan the item, and how many move.'), 'info', { side: 'left' });
        await t.type('#item', 'Ascorbic Acid 500', { delay: 100, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        const qty = await t.point('input[name="quantity"]', { ms: 300 });
        await qty.fill('');
        await qty.pressSequentially('10', { delay: 160 });
        await qty.press('Tab');
        await t.unbox();
        await t.wait(900);
        await t.say(l('Pindutin ang <b>Tapusin</b>: bababa ang stock sa una at tataas sa ikalawa.', 'Press <b>Finish</b>: the stock goes down at the first and up at the second.'), 'success', { side: 'left', ms: 1800 });
        await t.click('#finish_receiving_button', { after: 0 });
        await t.page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 6000 }).catch(() => {});
        if (await t.page.locator('#rpos-tut-print').count()) {
            await t.click('#rpos-tut-print-go', { ms: 900, after: 0 });
            await t.page.waitForURL(/\/receivings$/, { timeout: 15000 }).catch(() => {});
        }
        await t.reset();
        await t.end(l('Nailipat na ang stock!', 'The stock is moved!'));
    },
};
