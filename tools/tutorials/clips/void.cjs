// Pag-void ng benta: a completed sale found in Daily Sales, opened, voided with its reason, the VOID slip (only before
// the day's Z; the right to void: sales_delete) (#146; Taglish or English)
module.exports = {
    lead: { tl: 'Ang tapos nang benta na mali: i-void na may dahilan, may VOID slip para sa BIR.', en: 'A completed sale gone wrong: voided with its reason, with a VOID slip for the BIR.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        // a sale to void, rung before the title card (not in the video)
        const sale = await t.ringQuietly('Parace');
        const id = sale.replace(/\D/g, '');
        await t.go('sales');
        await t.title(l('Pag-void ng benta', 'Voiding a sale'), l('Kahera · may dahilan, bago ang Z-Reading', 'Register · with its reason, before the Z-Reading'));
        await t.say(l('Mali ang naibenta? Hindi binabago ang tapos nang benta: ini-void ito at ini-ring ulit.', 'A sale went wrong? A completed sale is never changed: it is voided and rung again.'), 'info', { side: 'left', ms: 1800 });
        await t.say(l('Buksan ang <b>Arawang benta</b>.', 'Open <b>Sales by day</b>.'), 'info', { side: 'left' });
        await t.click('#sales_takings_button', { after: 0 });
        await t.page.waitForURL(/sales\/manage/, { timeout: 15000 });
        await t.wait(1000);
        await t.say(l('Hanapin ang benta: i-type ang numero ng resibo.', 'Find the sale: type the receipt\'s number.'), 'info', { side: 'right' });
        await t.type('input[name="search"]', sale, { delay: 110, after: 0 });
        await t.page.waitForFunction((n) => document.querySelectorAll('a[href$="sales/edit/' + n + '"]').length > 0 && document.querySelectorAll('a[href*="sales/edit/"]').length <= 2, id, { timeout: 15000 }).catch(() => {});
        await t.wait(900);
        await t.say(l('Buksan ito.', 'Open it.'), 'info', { side: 'right' });
        await t.click('a[href$="sales/edit/' + id + '"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog-buttons [data-rpos-dialog-action="void"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Piliin kung bakit ito ini-void.', 'Choose why it is voided.'), 'info', { side: 'left' });
        await t.click('#rpos-dialog input[name="void_reason"][value="customer_cancelled"]', { after: 800 });
        await t.say(l('Pindutin ang <b>I-void</b>, saka OK.', 'Press <b>Void</b>, then OK.'), 'warning', { side: 'left' });
        await t.click('#rpos-dialog-buttons [data-rpos-dialog-action="void"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog .rpos-void-banner', { timeout: 15000 });
        await t.wait(2400);
        await t.say(l('Naka-VOID na: may numero, oras, at kung sino. I-print ang <b>VOID slip</b> para sa BIR.', 'It is VOID now, with its number, time and who did it. Print the <b>VOID slip</b> for the BIR.'), 'success', { side: 'left', ms: 1800 });
        await t.point('#rpos-void-slip-link', { ms: 1500 });
        await t.unbox();
        await t.end(l('Na-void ang benta, may dahilan!', 'The sale is voided, with its reason!'));
    },
};
