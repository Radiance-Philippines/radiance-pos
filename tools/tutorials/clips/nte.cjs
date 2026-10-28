// Notice to Explain: from a person's own records in Employees: tick the findings, the ground, the days to answer, the
// hearing; print or Word (#146; Taglish or English; employees)
module.exports = {
    lead: { tl: 'Notice to Explain mula sa sariling record ng tauhan, patas at may due process.', en: "A Notice to Explain from a person's own records, fair and with due process." },
    async run(t) {
        const l = t.l;
        await t.go('employees');
        await t.title(l('Notice to Explain (NTE)', 'A Notice to Explain (NTE)'), l('Mga tauhan · mula sa sariling record', 'Employees · from their own records'));
        await t.say(l('May dapat ipaliwanag ang isang tauhan? Sa <b>Mga tauhan</b>, pindutin ang <b>NTE</b> sa hilera niya.', 'Someone has something to explain? In <b>Employees</b>, press <b>NTE</b> on their line.'), 'info', { side: 'left', ms: 1800 });
        await t.click(t.page.locator('a[href*="nte/person/"]').nth(1), { after: 0 });
        await t.page.waitForURL(/nte\/person\//, { timeout: 15000 });
        await t.wait(1200);
        await t.say(l('Nakalista ang mga record niya: void, return, bawas sa stock. Lagyan ng tsek ang isasama, o <b>Select all</b>.', 'Their records are listed: voids, returns, stock cuts. Tick the ones to include, or <b>Select all findings</b>.'), 'info', { side: 'left', ms: 2200 });
        const all = t.page.locator('[data-rpos-nte-all]');
        if (await all.count()) { await t.click(all, { after: 900 }); }
        await t.say(l('Isulat ang paksa at ang batayan (ang patakarang nalabag), at ilang araw para sumagot: hindi bababa sa lima.', 'Write the subject and the ground (the rule broken), and the days to answer: five at least.'), 'info', { side: 'left', ms: 2200 });
        await t.page.mouse.wheel(0, 600);
        await t.wait(1200);
        await t.say(l('I-print o i-download sa Word. Ang NTE ay pagkakataong magpaliwanag, hindi hatol.', 'Print it or download it in Word. An NTE is a chance to explain, never a verdict.'), 'success', { side: 'left', ms: 2000 });
        await t.end(l('Handa na ang NTE, patas sa lahat!', 'The NTE is ready, and fair!'));
    },
};
