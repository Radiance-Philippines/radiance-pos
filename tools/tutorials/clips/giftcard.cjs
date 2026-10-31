// Gift card: a new card with its value, then paying with it at the register (Gift Card, its number) (#146; Taglish or
// English; needs giftcards)
module.exports = {
    lead: { tl: 'Gumawa ng gift card na may halaga, at ibayad ito sa Kahera.', en: 'Make a gift card with its value, and pay with it at the register.' },
    async run(t) {
        const l = t.l;
        await t.reset();
        await t.go('giftcards');
        await t.title(l('Gift card', 'Gift cards'), l('Gawin ang card, ibayad sa Kahera', 'Make a card, pay with it'));
        await t.say(l('Sa <b>Mga gift card</b>, pindutin ang <b>Bagong gift card</b>.', 'In <b>Gift Cards</b>, press <b>Add gift card</b>.'), 'info', { side: 'left' });
        await t.click(t.page.locator('button.modal-dlg[hx-get$="giftcards/view"]').first(), { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="giftcard_amount"]', { timeout: 10000 });
        await t.wait(900);
        const number = await t.page.locator('#rpos-dialog [name="giftcard_number"]').inputValue();
        await t.say(l('May numero na ang card. Ilagay ang halaga nito.', 'The card has its number. Type its value.'), 'info', { side: 'left' });
        await t.point('#rpos-dialog [name="giftcard_number"]', { ms: 900 });
        await t.type('#rpos-dialog [name="giftcard_amount"]', '500', { delay: 140, after: 600 });
        await t.say(l('Pindutin ang <b>I-submit</b>. Ibigay ang card sa customer.', 'Press <b>Save</b>. Hand the card to the customer.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 1800 });
        await t.say(l('Sa Kahera: i-ring ang mga item, saka piliin ang <b>Gift Card</b> sa bayad.', 'At the register: ring up the items, then choose <b>Gift Card</b> as the payment.'), 'info', { side: 'left' });
        await t.go('sales');
        await t.type('#item', 'Vitamin', { delay: 110, after: 900 });
        await t.click('.rpos-suggest[data-for="item"] .rpos-suggest-item', { after: 1100 });
        await t.choose('#payment_types', await t.page.locator('#payment_types option').filter({ hasText: 'Gift' }).first().getAttribute('value'));
        await t.say(l('I-type ang numero ng card, saka <b>Magdagdag ng bayad</b>.', 'Type the card\'s number, then <b>Take payment</b>.'), 'info', { side: 'left' });
        const field = await t.point('#amount_tendered', { ms: 300 });
        await field.fill('');
        await field.pressSequentially(String(t.value('SELECT giftcard_number FROM giftcards WHERE deleted = 0 ORDER BY giftcard_id DESC LIMIT 1') || number), { delay: 120 });
        await t.click('#add_payment_button', { after: 1400 });
        await t.say(l('Ibinawas ang benta sa laman ng card. Pindutin ang <b>Tapusin</b>.', 'The sale comes off the card\'s value. Press <b>Finish sale</b>.'), 'success', { side: 'left' });
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 }).catch(() => {});
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        if (await t.page.locator('#rpos-tut-print-go').count()) { await t.click('#rpos-tut-print-go', { ms: 900, after: 600 }); }
        await t.end(l('Nabayaran gamit ang gift card!', 'Paid with the gift card!'));
    },
};
