// Cash count: verify the opening cash at the start of a shift, the closing cash at its end (SHORT / OVER by itself)
module.exports = {
    title: ['Cash count ng shift', 'Panimulang cash at pagsara'],
    async run(t) {
        await t.go('cashups');
        // a shift left open by an earlier take is closed first (before the title card: not in the video)
        if (await t.page.locator('button:has-text("closing cash")').count()) {
            await t.page.click('button:has-text("closing cash")');
            const counted = t.page.locator('#rpos-dialog input[name$="amount_cash"]').first();
            await counted.waitFor({ timeout: 10000 });
            await counted.pressSequentially('1', { delay: 50 });
            await t.page.locator('#rpos-dialog textarea').waitFor({ timeout: 10000 });
            await t.page.locator('#rpos-dialog textarea').fill('Isinara para sa tutorial');
            await t.page.click('#rpos-dialog [data-rpos-dialog-action="submit"]');
            await t.wait(1500);
            await t.go('cashups');
        }
        await t.title('Cash count ng shift', 'Panimulang cash at pagsara');
        await t.say('Sa simula ng shift, buksan ang <b>Cash count</b> sa menu.', 'info', { side: 'left' });
        await t.point('a[href$="/cashups"]:has-text("Cash count")', { ms: 900 });
        await t.say('Pindutin ang <b>I-verify ang opening cash</b>.');
        await t.click('button:has-text("opening cash")', { after: 1100 });
        await t.say('Bilangin ang pera sa drawer at i-type ang halaga.', 'info', { side: 'left' });
        const open = await t.point('#rpos-dialog input[name="open_amount_cash"]', { ms: 300 });
        await open.fill('');
        await open.pressSequentially('2000', { delay: 160 });
        await t.unbox();
        await t.wait(500);
        await t.say('Pindutin ang <b>I-verify</b>. Handa na ang Kahera para magbenta.', 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.say('Sa dulo ng shift, pindutin ang <b>I-verify ang closing cash</b>.', 'info', { side: 'left' });
        await t.click('button:has-text("closing cash")', { after: 1200 });
        await t.say('Bilangin ulit ang pera sa drawer at i-type ito.', 'info', { side: 'left' });
        const close = await t.point('#rpos-dialog input[name$="amount_cash"]:not([name="open_amount_cash"])', { ms: 300 });
        await close.fill('');
        await close.pressSequentially('2150', { delay: 160 });
        await t.unbox();
        await t.wait(600);
        await t.say('Kusang kinukuwenta ang <b>SHORT / OVER</b>. Sobra o kulang? Isulat kung bakit.', 'warning', { side: 'left', ms: 1600 });
        await t.type('#rpos-dialog textarea', 'Sukli ng customer na hindi kinuha', { delay: 70, after: 600 });
        await t.say('Pindutin ang <b>I-verify</b>.', 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.end('Naka-record na ang cash count ng shift!');
    },
};
