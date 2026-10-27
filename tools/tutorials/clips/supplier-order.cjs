// Order sa supplier: Start from Low stock (from the sales history), the lines kept, the quantities, the order made
module.exports = {
    title: ['Order sa supplier', 'Receiving · Simulan sa low stock'],
    async run(t) {
        await t.reset();
        await t.go('receivings');
        await t.title('Order sa supplier', 'Receiving · Simulan sa low stock');
        await t.say('Sa <b>Receiving</b>, pindutin ang <b>Simulan sa low stock</b>.', 'info', { side: 'left' });
        await t.click('#rpos-low-stock-order', { after: 0 });
        await t.page.waitForURL(/orders\/low_stock/, { timeout: 15000 });
        await t.wait(1200);
        await t.say('Kinuwenta na ng POS kung ilan ang oorderin, mula sa nabenta sa nakaraang 30 araw.', 'info', { side: 'right', ms: 1800 });
        await t.point(t.page.locator('input[name^="packs["]').first(), { ms: 1200 });
        await t.unbox();
        await t.say('Palitan ang dami kung gusto mo.', 'info', { side: 'right' });
        const packs = await t.point(t.page.locator('input[name^="packs["]').nth(1), { ms: 250 });
        await packs.fill('');
        await packs.pressSequentially('20', { delay: 150 });
        await t.unbox();
        await t.wait(700);
        await t.say('Alisin ang tsek sa supplier o item na hindi pa oorderin.', 'info', { side: 'right' });
        const groups = t.page.locator('input[type="checkbox"]:not([name])');
        await t.click(groups.nth(1), { after: 1000 });
        await t.say('Pindutin ang <b>Gawin ang mga order</b>: isa bawat supplier.', 'success', { side: 'right' });
        await t.click('#rpos-suggest-submit', { after: 0 });
        await t.page.waitForLoadState('load');
        await t.wait(1500);
        await t.say('Handa na ang order. I-print, o i-email sa supplier kapag handa ka na.', 'success', { side: 'left', ms: 2200 });
        const send = t.page.locator('button:has-text("I-email"), a:has-text("I-email"), button:has-text("Email")').first();
        if (await send.count()) { await t.point(send, { ms: 1500 }); }
        await t.end('Handa na ang order sa supplier!');
    },
};
