// Mga barcode label: items ticked in the list, Generate Barcodes, the sheet printed for the shelves (#146; Taglish or
// English; needs items)
module.exports = {
    lead: { tl: 'Mga label na may barcode para sa estante at sa mga item.', en: 'Barcode labels for the shelves and the items.' },
    async run(t) {
        const l = t.l;
        await t.go('items');
        // the sheet opens in the same tab in the recording (the POS opens it in a new one)
        await t.page.evaluate(() => {
            const submit = HTMLFormElement.prototype.submit;
            HTMLFormElement.prototype.submit = function () { if (this.target === '_blank') { this.target = '_self'; } return submit.call(this); };
        });
        await t.title(l('Mga barcode label', 'Barcode labels'), l('Mga item · Gumawa ng barcode', 'Items · Generate Barcodes'));
        await t.say(l('Sa <b>Mga item</b>, lagyan ng tsek ang mga item na kailangan ng label.', 'In <b>Items</b>, tick the items that need labels.'), 'info', { side: 'left' });
        const boxes = t.page.locator('#items-body input[name="ids[]"]');
        await t.click(boxes.nth(0), { after: 500 });
        await t.click(boxes.nth(1), { after: 500 });
        await t.click(boxes.nth(2), { after: 800 });
        await t.say(l('Pindutin ang <b>Gumawa ng barcode</b>.', 'Press <b>Generate Barcodes</b>.'), 'info', { side: 'left' });
        await t.click('#generate_barcodes', { after: 0 });
        await t.page.waitForLoadState('load');
        await t.wait(1800);
        await t.say(l('Lalabas ang sheet ng mga label. I-print ito at idikit sa estante o sa item.', 'The sheet of labels comes up. Print it and stick them on the shelf or the item.'), 'success', { side: 'left', ms: 2000 });
        if (await t.page.locator('#rpos-tut-print-go').count()) { await t.click('#rpos-tut-print-go', { ms: 900, after: 600 }); }
        await t.end(l('Handa na ang mga label!', 'The labels are ready!'));
    },
};
