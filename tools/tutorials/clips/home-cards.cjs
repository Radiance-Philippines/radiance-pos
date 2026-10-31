// Ang Home: today's sales, the week, low stock to order, the best sellers, when the shop sells (#146; Taglish or
// English; anyone: each card only with its screen's grant). Points only.
module.exports = {
    lead: { tl: 'Ang benta ngayon, ang linggo, ang paubos na, ang mabenta, at kailan mabenta ang shop.', en: "Today's sales, the week, low stock, the best sellers and when the shop sells." },
    async run(t) {
        const l = t.l;
        await t.go('home');
        await t.page.waitForSelector('.rpos-home-panel[aria-busy="true"]', { state: 'detached', timeout: 15000 }).catch(() => {});
        await t.wait(800);
        await t.title(l('Ang Home', 'The Home screen'), l('Ngayong araw, sa isang tingin', 'Today, at a glance'));
        await t.say(l('Sa <b>Home</b>, ang araw ng shop sa isang tingin. Nakikita lang ng bawat tao ang sa kanyang mga screen.', "On <b>Home</b>, the shop's day at a glance. Each person sees only their own screens' cards."), 'info', { side: 'right', ms: 2200 });
        for (const [panel, tl, en] of [
            ['today', 'Ang benta mo ngayong araw.', 'Your sales today.'],
            ['sales_week', 'Ang benta ng huling 7 araw.', 'The sales of the last 7 days.'],
            ['notices', 'Ang mga anunsyo para sa iyo.', 'The notices for you.'],
            ['low_stock', 'Ang mga paubos na: i-order bago maubos.', 'Running low: order before it runs out.'],
            ['expiring', 'Ang malapit nang mag-expire, bawat branch.', 'What expires soon, at each branch.'],
            ['top_items', 'Ang pinakamabenta.', 'The best sellers.'],
            ['operations', 'Kailan mabenta ang shop: ang oras ng pagbukas at pagsara.', 'When the shop sells: the hours to open and close.'],
        ]) {
            const sel = '.rpos-home-panel-' + panel;
            if (!(await t.page.locator(sel).count())) { continue; }
            await t.page.locator(sel).scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l(tl, en), 'info', { side: 'right', ms: 1400 });
            await t.point(sel, { ms: 1300 });
            await t.unbox();
        }
        // #179: the "For you" band: the setup list, free training, Refer & earn, the tutorials
        if (await t.page.locator('.rpos-home-foryou').count()) {
            await t.page.locator('.rpos-home-foryou').scrollIntoViewIfNeeded().catch(() => {});
            await t.say(l('Sa <b>Para sa iyo</b>: ang listahan ng setup, libreng training, Refer & earn at ang mga tutorial.', 'Under <b>For you</b>: the setup list, free training, Refer & earn and the tutorials.'), 'info', { side: 'right', ms: 1800 });
            await t.point('.rpos-home-foryou', { ms: 1500 });
            await t.unbox();
        }
        await t.say(l('Pindutin ang isang card para buksan ang buong report.', 'Press a card to open its full report.'), 'success', { side: 'right' });
        await t.end(l('Kilala mo na ang Home!', 'Now you know Home!'));
    },
};
