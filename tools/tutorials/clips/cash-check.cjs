// Does the cash match the sales? (#176; owner, 2026-10-31: owners must see that the cash counts are matched against the
// sales): the owner's Cash count of the day (each shift, who counted, SHORT / OVER and why), a shift's slip (the drawer
// worked out from its own sales), the day's payments report (its cash = the shifts' cash sales), the earlier days.
// Recorded right after cash-count, on the same seeded copy, signed in as the owner (TUTORIAL_USER=admin). Taglish or
// English (#142).
module.exports = {
    lead: { tl: 'Ang cash count ng bawat shift, tinapat sa sarili nitong benta: kita ng may-ari ang kulang o sobra at kung bakit.', en: 'Every shift\'s cash count, matched against its own sales: the owner sees what was short or over, and why.' },
    async run(t) {
        const l = t.l;
        const page = t.page;
        await t.go('cashups');
        await t.title(l('Tapat ba ang cash sa benta?', 'Does the cash match the sales?'), l('Ang cash count ng bawat shift', 'Every shift\'s cash count'));
        await t.say(l('Sa <b>Cash count</b>, kita ang bawat shift ngayong araw: sino ang nagbilang, at kulang o sobra.', 'In <b>Cash count</b>, every shift of the day: who counted, and short or over.'), 'info', { side: 'left', ms: 2000 });
        await t.point('.rpos-cashup-shifts', { ms: 2200 });
        await t.unbox();
        await t.say(l('Ang Shift 1: kulang ng 10 piso, at may isinulat na dahilan.', 'Shift 1: 10 pesos short, with the reason written.'), 'warning', { side: 'left' });
        await t.point('.rpos-cashup-shift >> nth=0', { ms: 1800 });
        await t.unbox();
        await t.say(l('Buksan ang slip ng shift para makita ang buong tapat.', 'Open the shift\'s slip to see the whole match.'), 'info', { side: 'left' });
        await t.point('.rpos-cashup-shift-slip >> nth=0', { ms: 900 });
        const slip = await page.locator('.rpos-cashup-shift-slip').first().getAttribute('href');
        await t.go(slip.replace(/^.*?\/cashups\//, 'cashups/'));
        await t.say(l('Panimulang cash, dagdag ang benta na cash ng shift, bawas ang return at gastos: ito ang dapat nasa drawer, katabi ng nabilang.', 'The opening cash, plus the shift\'s cash sales, less returns and expenses: what the drawer should hold, beside what was counted.'), 'info', { side: 'left', ms: 2600 });
        await t.wait(1800);

        // the day's payments: its cash is the two shifts' cash sales together
        await t.say(l('Ihambing sa report ng bayad ngayong araw, sa <b>Mga report</b>.', 'Compare with today\'s payments report, in <b>Reports</b>.'), 'info', { side: 'right' });
        await t.go('reports/summary_payments');
        await t.wait(1400);
        await t.say(l('Ang Cash dito ay ang benta na cash ng Shift 1 at Shift 2; ang GCash, ang GCash ng dalawa.', 'The Cash here is Shift 1\'s and Shift 2\'s cash sales together; the GCash, both shifts\' GCash.'), 'info', { side: 'right', ms: 2400 });
        await t.point('tr:has(td:text-is("Cash")) >> nth=0', { ms: 2400 });
        await t.unbox();

        // the earlier days, both branches
        await t.go('cashups');
        await t.say(l('Sa <b>Kasaysayan</b>, ang mga nakaraang araw: pumili ng mga araw.', 'In <b>History</b>, the earlier days: choose the days.'), 'info', { side: 'left' });
        await t.page.mouse.wheel(0, 500);
        await t.wait(600);
        const range = page.locator('#daterangepicker').first();
        if (await range.count()) {
            await t.click(range, { after: 1200 });
            const week = page.locator('.daterangepicker .ranges li').filter({ hasText: /Huling 7|Last 7/i }).first();
            if (await week.count()) { await t.click(week, { after: 1800 }); } else { await page.keyboard.press('Escape'); }
        }
        await t.say(l('Bawat shift ng bawat branch: ang nabilang, at ang kulang o sobra.', 'Every shift of every branch: what was counted, and what was short or over.'), 'info', { side: 'left', ms: 2200 });
        await t.wait(1600);
        await t.end(l('Kita mo kung tapat ang bawat shift!', 'You can see whether every shift matches!'));
    },
};
