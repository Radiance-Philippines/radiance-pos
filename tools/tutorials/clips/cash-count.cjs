// Cash count: verify the opening cash at the start of a shift, the closing cash at its end (SHORT / OVER by itself;
// Taglish or English, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        await t.go('cashups');
        // a shift left open by an earlier take is closed first (before the title card: not in the video)
        if (await t.page.locator('button:has-text("closing cash")').count()) {
            await t.page.click('button:has-text("closing cash")');
            const counted = t.page.locator('#rpos-dialog input[name$="amount_cash"]').first();
            await counted.waitFor({ timeout: 10000 });
            await counted.pressSequentially('1', { delay: 50 });
            await t.page.locator('#rpos-dialog textarea').waitFor({ timeout: 10000 });
            await t.page.locator('#rpos-dialog textarea').fill(l('Isinara para sa tutorial', 'Closed for the tutorial'));
            await t.page.click('#rpos-dialog [data-rpos-dialog-action="submit"]');
            await t.wait(1500);
            await t.go('cashups');
        }
        await t.title(l('Cash count ng shift', 'The shift\'s cash count'), l('Panimulang cash at pagsara', 'The opening cash and the closing cash'));
        await t.say(l('Sa simula ng shift, buksan ang <b>Cash count</b> sa menu.', 'At the start of the shift, open <b>Cashups</b> in the menu.'), 'info', { side: 'left' });
        await t.point('a[href$="/cashups"]:has-text("' + l('Cash count', 'Cashups') + '")', { ms: 900 });
        await t.say(l('Pindutin ang <b>I-verify ang opening cash</b>.', 'Press <b>Verify the opening cash</b>.'));
        await t.click('button:has-text("opening cash")', { after: 1100 });
        await t.say(l('Bilangin ang pera sa drawer at i-type ang halaga.', 'Count the money in the drawer and type the amount.'), 'info', { side: 'left' });
        const open = await t.point('#rpos-dialog input[name="open_amount_cash"]', { ms: 300 });
        await open.fill('');
        await open.pressSequentially('2000', { delay: 160 });
        await t.unbox();
        await t.wait(500);
        await t.say(l('Pindutin ang <b>I-verify</b>. Handa na ang Kahera para magbenta.', 'Press <b>Verify</b>. The register is ready to sell.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.say(l('Sa dulo ng shift, pindutin ang <b>I-verify ang closing cash</b>.', 'At the end of the shift, press <b>Verify the closing cash</b>.'), 'info', { side: 'left' });
        await t.click('button:has-text("closing cash")', { after: 1200 });
        await t.say(l('Bilangin ulit ang pera sa drawer at i-type ito.', 'Count the drawer again and type it.'), 'info', { side: 'left' });
        const close = await t.point('#rpos-dialog input[name$="amount_cash"]:not([name="open_amount_cash"])', { ms: 300 });
        await close.fill('');
        await close.pressSequentially('2150', { delay: 160 });
        await t.unbox();
        await t.wait(600);
        await t.say(l('Kusang kinukuwenta ang <b>SHORT / OVER</b>. Sobra o kulang? Isulat kung bakit.', '<b>SHORT / OVER</b> is worked out by itself. Short or over? Write why.'), 'warning', { side: 'left', ms: 1600 });
        await t.type('#rpos-dialog textarea', l('Sukli ng customer na hindi kinuha', 'Change a customer did not take'), { delay: 70, after: 600 });
        await t.say(l('Pindutin ang <b>I-verify</b>.', 'Press <b>Verify</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.end(l('Naka-record na ang cash count ng shift!', 'The shift\'s cash count is recorded!'));
    },
};
