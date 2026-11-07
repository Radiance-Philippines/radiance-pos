// Itama ang isang receiving: Detailed Receivings > its Edit, the DR number or the note changed, its receipt again
// (#146; Taglish or English; reports_receivings). The items and their stock stay as received.
// #199 (#220): changing or deleting a receiving is the owner's or an admin's; its date locked after 24 hours
module.exports = {
    lead: { tl: 'Itama ang DR number o tala ng isang receiving, at i-print ulit ang resibo nito.', en: "Correct a receiving's DR number or note, and print its receipt again." },
    async run(t) {
        const l = t.l;
        await t.go('reports/detailed_receivings');
        // the report opens on today; the seeded shop's receivings are in the days before: the last 7 days (before the title)
        const parts = new URL(t.page.url()).pathname.split('/');
        const at = parts.findIndex((p) => /^\d{4}-\d{2}-\d{2}$/.test(p));
        if (at > 0) {
            parts[at] = new Date(Date.now() - 7 * 86400000).toISOString().slice(0, 10);
            await t.go(parts.slice(2).join('/'));
        }
        await t.page.waitForSelector('a.modal-dlg[hx-get*="receivings/edit/"]', { timeout: 15000 });
        await t.wait(800);
        await t.title(l('Itama ang receiving', 'Correcting a receiving'), l('Mga report · Detalyadong report ng receiving', 'Reports · Receivings in detail'));
        await t.say(l('Sa <b>Detalyadong report ng receiving</b>, nakalista ang bawat receiving at ang mga item nito.', 'In <b>Receivings in detail</b>, every receiving is listed with its items.'), 'info', { side: 'right', ms: 1800 });
        await t.say(l('Pindutin ang <b>Edit</b> ng receiving na itatama.', 'Press <b>Edit</b> on the receiving to correct.'), 'info', { side: 'right' });
        await t.click(t.page.locator('a.modal-dlg[hx-get*="receivings/edit/"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog #recv_edit_reference', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang <b>RECV</b> na numero ay nagbubukas ng resibo nito para i-print ulit.', "The <b>RECV</b> number opens its receipt to print again."), 'info', { side: 'left', ms: 1700 });
        await t.point('#rpos-dialog #receipt_number', { ms: 1300 });
        await t.unbox();
        await t.say(l('Itama ang <b>DR number</b> o ang <b>tala</b>. Hindi nagbabago ang mga item at ang stock.', 'Correct the <b>DR number</b> or the <b>note</b>. The items and the stock stay as received.'), 'info', { side: 'left', ms: 2000 });
        const ref = t.page.locator('#rpos-dialog #recv_edit_reference');
        await ref.fill('');
        await t.type('#rpos-dialog #recv_edit_reference', 'DR-' + String(Date.now()).slice(-5), { delay: 100, after: 500 });
        // #199: changing or deleting a receiving is the owner's or an admin's own permission; its date locks after 24 hours
        await t.say(l('Ang may-ari o admin lang ang nakakapagpalit o nakakapagbura ng receiving. Pagkalipas ng 24 oras, sila lang din ang makakapagpalit ng petsa nito.', 'Only the owner or an admin can change or delete a receiving. After 24 hours, only they can change its date too.'), 'warning', { side: 'left', ms: 2200 });
        if (await t.page.locator('#rpos-dialog #rpos-recv-date-note').count()) {
            await t.point('#rpos-dialog #rpos-recv-date-note', { ms: 1500 });
            await t.unbox();
        }
        await t.say(l('Pindutin ang <b>I-submit</b>. Nakatala sa activity log ang pagbabago.', 'Press <b>Save</b>. The change is in the activity log.'), 'success', { side: 'left', ms: 1700 });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.end(l('Naitama ang receiving!', 'The receiving is corrected!'));
    },
};
