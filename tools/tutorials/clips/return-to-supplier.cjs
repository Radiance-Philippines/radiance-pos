// Ibalik sa supplier: Receivings in Return mode, the supplier, the items going back and how many, the reason, Finish
// (the stock goes down) (#146; Taglish or English; receivings)
module.exports = {
    lead: { tl: 'Ibalik ang paninda sa supplier: bababa ang stock at may resibo ang pagbalik.', en: 'Return goods to the supplier: the stock goes down and the return has its receipt.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('receivings');
        await t.title(l('Ibalik sa supplier', 'Return to the supplier'), l('Receiving · Return', 'Receiving · Return'));
        await t.say(l('Sa <b>Receiving</b>, piliin ang <b>Return</b> sa mode.', 'In <b>Receiving</b>, choose <b>Return</b> as the mode.'), 'info', { side: 'left' });
        await t.choose('#rpos-mode', 'return', { after: 1200 });
        await t.say(l('Piliin ang supplier.', 'Choose the supplier.'), 'info', { side: 'left' });
        await t.type('#supplier', 'Western Visayas', { delay: 90, after: 900 });
        await t.click('.rpos-suggest[data-for="supplier"] .rpos-suggest-item', { after: 0 });
        await t.page.waitForSelector('#remove_supplier_button', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('I-type o i-scan ang item na ibabalik, at kung ilan.', 'Type or scan the item going back, and how many.'), 'info', { side: 'left' });
        await t.type('#item', 'Ascorbic Acid 500', { delay: 100, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1300 });
        const qty = await t.point('input[name="quantity"]', { ms: 300 });
        await qty.fill('');
        await qty.pressSequentially('2', { delay: 160 });
        await qty.press('Tab');
        await t.unbox();
        await t.wait(900);
        await t.say(l('Isulat kung bakit: sira, expired, o mali ang dumating.', 'Write why: damaged, expired, or the wrong item came.'), 'info', { side: 'left', ms: 1700 });
        await t.type('#comment', l('Expired na (SAMPLE).', 'Expired (SAMPLE).'), { delay: 70, after: 500 });
        await t.say(l('Pindutin ang <b>Tapusin</b>: bababa ang stock.', 'Press <b>Finish</b>: the stock goes down.'), 'success', { side: 'left' });
        await t.click('#finish_receiving_button', { after: 0 });
        await t.page.waitForURL(/receivings\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 6000 }).catch(() => {});
        if (await t.page.locator('#rpos-tut-print').count()) {
            await t.say(l('Ang resibo ng pagbalik. Pindutin ang <b>Print</b> at ibigay sa supplier.', "The return's receipt. Press <b>Print</b> and give it to the supplier."), 'success', { side: 'left', ms: 1700 });
            await t.click('#rpos-tut-print-go', { ms: 1000, after: 0 });
            await t.page.waitForURL(/\/receivings$/, { timeout: 15000 }).catch(() => {});
        }
        await t.reset();
        await t.end(l('Naibalik na sa supplier!', 'Returned to the supplier!'));
    },
};
