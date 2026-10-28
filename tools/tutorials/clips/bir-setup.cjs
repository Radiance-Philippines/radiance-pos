// Ang BIR setup: the shop's details as on its Certificate of Registration (2303), VAT, the POS machines and "Use on
// this device", the footer's BIR badge (#146; Taglish or English; the owner or an admin). Shown, nothing changed.
module.exports = {
    lead: { tl: 'Ang detalye ng shop sa BIR, ang VAT, ang mga machine at ang BIR badge.', en: "The shop's BIR details, its VAT, the machines and the BIR badge." },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/tax');
        await t.title(l('Ang BIR setup', 'The BIR setup'), l('Mga setting · Buwis', 'Configuration · Tax'));
        await t.say(l('Sa <b>Mga setting</b>, tab na <b>Buwis</b>. I-type nang eksakto ang nasa Certificate of Registration (2303) ng shop.', 'In <b>Configuration</b>, the <b>Tax</b> tab. Type exactly what the shop\'s Certificate of Registration (2303) says.'), 'info', { side: 'right', ms: 2400 });
        await t.point('#bir_registered_name', { ms: 900 });
        await t.point('#business_tin', { ms: 900 });
        await t.unbox();
        await t.say(l('VAT-registered o Non-VAT, gaya ng nasa 2303. Dito nakabatay ang VAT sa resibo at ang mga BIR form.', 'VAT-registered or Non-VAT, as on the 2303. The receipt\'s VAT and the BIR forms follow it.'), 'info', { side: 'right', ms: 2200 });
        await t.point('#bir_vat_status', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang bawat PC na nagpi-print ng resibo ay isang machine, may MIN at serial mula sa PTU.', 'Every PC that prints receipts is a machine, with the MIN and serial of its PTU.'), 'info', { side: 'right', ms: 2000 });
        await t.page.locator('button[hx-post$="config/use_machine/1"], button[hx-get$="config/machine/0"]').first().scrollIntoViewIfNeeded().catch(() => {});
        await t.point(t.page.locator('button[hx-get$="config/machine/0"]').first(), { ms: 1200 });
        await t.unbox();
        await t.say(l('Sa PC na iyon mismo, pindutin ang <b>Use on this device</b>: doon na ito mananatili.', 'On that very PC, press <b>Use on this device</b>: it stays set there.'), 'info', { side: 'right', ms: 1800 });
        const use = t.page.locator('button[hx-post*="config/use_machine/"]').first();
        if (await use.count()) { await t.point(use, { ms: 1400 }); await t.unbox(); }
        await t.say(l('Sa ibaba ng bawat screen, sinasabi ng <b>BIR badge</b> kung may kulang pa. Kumpleto: BIR Compliant.', 'At the bottom of every screen, the <b>BIR badge</b> says what is still missing. All set: BIR Compliant.'), 'success', { side: 'left', ms: 2200 });
        const badge = t.page.locator('#footer a[href*="setup"], #footer [class*="bir"]').first();
        if (await badge.count()) { await t.point(badge, { ms: 1500 }); await t.unbox(); }
        await t.end(l('Handa sa BIR ang shop!', 'The shop is ready for the BIR!'));
    },
};
