// Order sa supplier: Start from Low stock (from the sales history), the lines kept, the quantities, the order made
// (Taglish or English, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('receivings');
        await t.title(l('Order sa supplier', 'Ordering from suppliers'), l('Receiving · Simulan sa low stock', 'Receivings · Start from low stock'));
        await t.say(l('Sa <b>Receiving</b>, pindutin ang <b>Simulan sa low stock</b>.', 'In <b>Receivings</b>, press <b>Start from low stock</b>.'), 'info', { side: 'left' });
        await t.click('#rpos-low-stock-order', { after: 0 });
        await t.page.waitForURL(/orders\/low_stock/, { timeout: 15000 });
        await t.wait(1200);
        await t.say(l('Kinuwenta na ng POS kung ilan ang oorderin, mula sa nabenta sa nakaraang 30 araw.', 'The POS has worked out how many to order, from the last 30 days\' sales.'), 'info', { side: 'right', ms: 1800 });
        await t.point(t.page.locator('input[name^="packs["]').first(), { ms: 1200 });
        await t.unbox();
        await t.say(l('Palitan ang dami kung gusto mo.', 'Change a quantity if you want.'), 'info', { side: 'right' });
        const packs = await t.point(t.page.locator('input[name^="packs["]').nth(1), { ms: 250 });
        await packs.fill('');
        await packs.pressSequentially('20', { delay: 150 });
        await t.unbox();
        await t.wait(700);
        await t.say(l('Alisin ang tsek sa supplier o item na hindi pa oorderin.', 'Untick a supplier or an item not to order yet.'), 'info', { side: 'right' });
        const groups = t.page.locator('input[type="checkbox"]:not([name])');
        await t.click(groups.nth(1), { after: 1000 });
        await t.say(l('Pindutin ang <b>Gawin ang mga order</b>: isa bawat supplier.', 'Press <b>Create the orders</b>: one for each supplier.'), 'success', { side: 'right' });
        await t.click('#rpos-suggest-submit', { after: 0 });
        await t.page.waitForLoadState('load');
        await t.wait(1500);
        await t.say(l('Handa na ang order. I-print, o i-email sa supplier kapag handa ka na.', 'The order is ready. Print it, or email it to the supplier when you are ready.'), 'success', { side: 'left', ms: 2200 });
        const send = t.page.locator('button:has-text("I-email"), a:has-text("I-email"), button:has-text("Email")').first();
        if (await send.count()) { await t.point(send, { ms: 1500 }); }
        await t.end(l('Handa na ang order sa supplier!', 'The supplier\'s order is ready!'));
    },
};
