// Maraming item nang sabay: tick them, Bulk Edit, change only what is typed (#146; Taglish or English; items)
module.exports = {
    lead: { tl: 'Baguhin ang maraming item nang sabay: ang naka-type lang ang mababago.', en: 'Change many items at once: only what you type changes.' },
    async run(t) {
        const l = t.l;
        await t.go('items');
        await t.title(l('Sabay-sabay na pag-edit', 'Edit selected'), l('Mga item · maraming item nang sabay', 'Items · many at once'));
        await t.say(l('I-check ang mga item na babaguhin.', 'Tick the items to change.'), 'info', { side: 'right' });
        await t.click(t.page.locator('#items-body input[name="ids[]"]').nth(0), { after: 400 });
        await t.click(t.page.locator('#items-body input[name="ids[]"]').nth(1), { after: 600 });
        await t.say(l('Pindutin ang <b>Sabay-sabay na pag-edit</b>.', 'Press <b>Edit selected</b>.'), 'info', { side: 'right' });
        await t.click('#bulk_edit', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [name="reorder_level"]', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Ang iniwang blangko ay hindi nagbabago. I-type lang ang babaguhin, gaya ng <b>Reorder level</b>.', 'What you leave empty stays as it is. Type only what changes, like <b>Reorder at</b>.'), 'info', { side: 'left', ms: 2200 });
        await t.type('#rpos-dialog [name="reorder_level"]', '15', { delay: 120, after: 600 });
        await t.say(l('Pindutin ang <b>I-submit</b>: magbabago ang lahat ng naka-check.', 'Press <b>Save</b>: every ticked item changes.'), 'success', { side: 'left' });
        await t.click('#rpos-dialog [data-rpos-dialog-action="submit"]', { after: 0 });
        await t.page.waitForSelector('#rpos-dialog [data-rpos-dialog-confirm], .rpos-confirm', { timeout: 3000 }).then(() => t.click('#rpos-dialog [data-rpos-dialog-confirm], .rpos-confirm [data-confirm]', { after: 0 })).catch(() => {});
        await t.wait(2000);
        await t.end(l('Nabago na ang mga item!', 'The items are changed!'));
    },
};
