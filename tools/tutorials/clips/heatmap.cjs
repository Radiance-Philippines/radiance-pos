// Kailan mabenta ang shop: the operations heatmap, by day and hour, with the suggested opening and closing (#146;
// Taglish or English; reports_operations). Points only.
module.exports = {
    lead: { tl: 'Kailan mabenta ang shop, ayon sa araw at oras, at ang mungkahing oras ng pagbukas at pagsara.', en: 'When the shop sells, by day and hour, and the suggested opening and closing time.' },
    async run(t) {
        const l = t.l;
        await t.go('reports/operations_heatmap');
        await t.page.waitForSelector('.rpos-ops-view', { timeout: 15000 }).catch(() => {});
        await t.wait(800);
        await t.title(l('Kailan mabenta ang shop', 'When the shop sells'), l('Mga report · Operasyon', 'Reports · Operations'));
        await t.say(l('Ang bawat kahon: isang oras ng isang araw. Mas matingkad, mas maraming benta.', 'Each box: an hour of a day. The deeper the colour, the more it sells.'), 'info', { side: 'right', ms: 2000 });
        await t.point('.rpos-ops-view', { ms: 1600 });
        await t.unbox();
        await t.say(l('Piliin kung ano ang ipapakita: benta, bilang ng transaksyon, o mga item.', 'Choose what it shows: sales, the number of sales, or items.'), 'info', { side: 'right', ms: 1700 });
        await t.point('.rpos-ops-measure', { ms: 1300 });
        await t.unbox();
        if (await t.page.locator('.rpos-ops-suggest').count()) {
            await t.page.locator('.rpos-ops-suggest').scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Ang mungkahi ni Sinag: kailan magbukas at magsara ayon sa benta.', "Sinag's suggestion: when to open and close, from the sales."), 'success', { side: 'right', ms: 1800 });
            await t.point('.rpos-ops-suggest', { ms: 1500 });
            await t.unbox();
        }
        await t.end(l('Alam mo na kung kailan mabenta!', 'Now you know when it sells!'));
    },
};
