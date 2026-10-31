// Ang stock card ng item: every sale, receiving and count that moved its stock (Inventory Count Details) (#146;
// Taglish or English; needs items)
module.exports = {
    lead: { tl: 'Bawat galaw ng stock ng isang item: benta, receiving, at mano-manong bilang.', en: "Every move of an item's stock: sales, receivings and counts by hand." },
    async run(t) {
        const l = t.l;
        await t.go('items');
        await t.title(l('Ang stock card ng item', 'An item\'s stock card'), l('Mga item · Detalye ng bilang ng imbentaryo', 'Items · Stock history'));
        await t.say(l('Bakit ganito ang stock? Hanapin ang item sa <b>Mga item</b>.', 'Why is the stock what it is? Find the item in <b>Items</b>.'), 'info', { side: 'left' });
        await t.type('input[name="search"]', 'Vitamin B1', { delay: 110, after: 300 });
        await t.page.waitForFunction(() => document.querySelectorAll('a[href*="items/count_details/"]').length === 1, null, { timeout: 15000 }).catch(() => {});
        await t.wait(900);
        await t.say(l('Pindutin ang <b>Detalye ng bilang ng imbentaryo</b> sa hilera ng item.', 'Press <b>Stock history</b> on the item\'s line.'), 'info', { side: 'left' });
        await t.click(t.page.locator('a[href*="items/count_details/"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog .rpos-tl, #rpos-dialog .rpos-tl-none', { timeout: 15000 });
        await t.wait(1200);
        await t.say(l('Nakalista ayon sa araw ang bawat galaw ng stock: benta (POS), receiving (RECV), at mano-manong bilang, may oras at tao.', 'Every move of its stock is listed by day: sales (POS), receivings (RECV) and counts by hand, with the time and the person.'), 'info', { side: 'left', ms: 2200 });
        await t.point('#rpos-dialog .rpos-tl-move', { ms: 1500 });
        await t.unbox();
        await t.say(l('Ang bawas na walang dahilan ang unang dapat itanong.', 'A cut with no reason written is the first one to ask about.'), 'warning', { side: 'left', ms: 1600 });
        await t.end(l('Alam mo na kung saan napunta ang stock!', 'Now you know where the stock went!'));
    },
};
