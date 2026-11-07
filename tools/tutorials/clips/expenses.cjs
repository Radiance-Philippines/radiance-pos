// Gastos: an expense of the shop (its category, amount, how it was paid), counted in the day's cash (#146; Taglish or
// English; expenses)
// #211 (#220): the expense's branch, and After expenses in the reports
module.exports = {
    lead: { tl: 'Itala ang gastos ng shop, ang kategorya at kung paano ito binayaran.', en: "Record the shop's expense, its category and how it was paid." },
    async run(t) {
        const l = t.l;
        // a category to file it under, made before the title card when the tutorial shop has none (not in the video)
        if (!t.value('SELECT COUNT(*) FROM expense_categories WHERE deleted = 0')) {
            await t.go('expenses_categories');
            await t.page.locator('button.modal-dlg[hx-get$="expenses_categories/view"]').first().click();
            await t.page.locator('#rpos-dialog [name="category_name"]').fill(l('Gamit sa shop (SAMPLE)', 'Shop supplies (SAMPLE)'));
            await t.page.click('#rpos-dialog [data-rpos-dialog-action="submit"]');
            await t.wait(1500);
        }
        await t.go('expenses');
        await t.title(l('Pagtatala ng gastos', 'Recording an expense'), l('Mga gastos · kategorya at halaga', 'Expenses · category and amount'));
        await t.say(l('Sa <b>Mga gastos</b>, pindutin ang <b>Bagong gastos</b>.', 'In <b>Expenses</b>, press <b>Add expense</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="expenses/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="description"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Piliin ang kategorya ng gastos.', 'Choose the expense\'s category.'), 'info', { side: 'left' });
        const cat = await t.page.locator('#rpos-dialog [name="expense_category_id"] option:not([value=""])').first().getAttribute('value');
        await t.choose('#rpos-dialog [name="expense_category_id"]', cat);
        await t.say(l('Ilagay ang halaga at kung para saan.', 'Type the amount and what it was for.'), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="amount"]', '150', { delay: 140, after: 300 });
        await t.type('#rpos-dialog [name="description"]', l('Tubig at yelo', 'Water and ice'), { delay: 70, after: 600 });
        await t.say(l('Paano ito binayaran: cash mula sa drawer ay bawas sa cash count ng shift.', 'How it was paid: cash from the drawer comes off the shift\'s cash count.'), 'info', { side: 'left', ms: 1800 });
        await t.point('#rpos-dialog [name="payment_type"]', { ms: 1200 });
        await t.unbox();
        // #211: each expense has its branch (the person's own first), so a branch's report takes off only its own
        if (await t.page.locator('#rpos-dialog #location_id').count()) {
            await t.say(l('Ang <b>Branch</b> ng gastos: dito ito ibinabawas sa <b>Pagkatapos ng gastos</b> ng report. Ang upa ng opisina, <b>Buong shop</b>.', 'The expense\'s <b>Branch</b>: its report\'s <b>After expenses</b> takes it off there. The office rent is <b>Shop-wide</b>.'), 'info', { side: 'left', ms: 2200 });
            await t.point('#rpos-dialog #location_id', { ms: 1400 });
            await t.unbox();
        }
        await t.say(l('Pindutin ang <b>I-submit</b>.', 'Press <b>Save</b>.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('Naitala ang gastos!', 'The expense is recorded!'));
    },
};
