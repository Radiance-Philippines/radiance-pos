// Item kit: one item made of several, sold together (#146; Taglish or English; item_kits)
module.exports = {
    lead: { tl: 'Isang item na binubuo ng ilang item, sabay na ibinebenta.', en: 'One item made of several, sold together.' },
    async run(t) {
        const l = t.l;
        const n = String(Date.now()).slice(-3);
        await t.go('item_kits');
        await t.title(l('Item kit', 'Item kits'), l('Mga item kit · ilang item sa isa', 'Item Kits · several items in one'));
        await t.say(l('Sa <b>Mga item kit</b>, pindutin ang <b>Bagong item kit</b>.', 'In <b>Item Kits</b>, press <b>New Item Kit</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('.modal-dlg[hx-get$="item_kits/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="name"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang pangalan ng kit.', "The kit's name."), 'info', { side: 'left' });
        await t.type('#rpos-dialog [name="name"]', l('Pang-ubo na pakete (SAMPLE ' + n + ')', 'Cough pack (SAMPLE ' + n + ')'), { delay: 70, after: 500 });
        for (const q of ['Parace', 'Vitamin']) {
            await t.say(l('Idagdag ang item: i-type at piliin.', 'Add an item: type it and pick it.'), 'info', { side: 'left' });
            await t.page.locator('#rpos-dialog #item').click();
            await t.page.locator('#rpos-dialog #item').pressSequentially(q, { delay: 90 });
            await t.page.locator('#rpos-dialog #item_suggestions li[role="option"]').first().waitFor({ timeout: 10000 });
            await t.wait(500);
            await t.click(t.page.locator('#rpos-dialog #item_suggestions li[role="option"]').first(), { after: 800 });
        }
        await t.say(l('Ang <b>discount</b> ng kit, sa porsiyento o halaga: 0 kung wala.', "The kit's <b>discount</b>, a percent or an amount: 0 if none."), 'info', { side: 'left', ms: 1600 });
        await t.type('#rpos-dialog [name="kit_discount"]', '5', { delay: 120, after: 500 });
        await t.say(l('Ang dami ng bawat isa sa kit.', 'How many of each are in the kit.'), 'info', { side: 'left' });
        await t.point('#rpos-dialog #item_kit_items', { ms: 1400 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>. Sa Kahera, i-type ang pangalan ng kit.', 'Press <b>Submit</b>. At the register, type the kit\'s name.'), 'success', { side: 'left', ms: 1700 });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 2000 });
        await t.end(l('Handa na ang kit!', 'The kit is ready!'));
    },
};
