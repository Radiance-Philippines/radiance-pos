// Pag-return: Return mode, the receipt's number, the cash back, Complete (Taglish or English, #142)
module.exports = {
    async run(t) {
        const l = t.l;
        // a sale to take back: the newest completed one the tutorial shop has
        await t.reset();
        await t.go('sales');
        await t.title(l('Paano mag-return', 'How to take a return'), l('Kahera · Return (isinauli)', 'Register · Return'));
        await t.say(l('Sa <b>Transaksyon</b>, piliin ang <b>Return (isinauli)</b>.', 'In <b>Sale type</b>, choose <b>Return</b>.'), 'info', { side: 'left' });
        await t.click('#mode_form button:has-text("' + l('Resibo ng benta', 'Sales receipt') + '")', { after: 700 });
        await t.click('.dropdown-menu a:has-text("Return")', { after: 0 });
        await t.page.waitForSelector('#mode_form button:has-text("Return")', { timeout: 10000 });
        await t.wait(800);
        const receipt = t.newestSale();
        // the number changes with every take: Sinag's voice says it without (#145)
        await t.say(l('I-type o i-scan ang numero ng resibo, gaya ng <b>' + receipt + '</b>.', 'Type or scan the receipt\'s number, like <b>' + receipt + '</b>.'),
            'info', { voice: l('I-type o i-scan ang numero ng resibo.', 'Type or scan the receipt\'s number.') });
        await t.type('#item', receipt, { delay: 120, after: 1000 });
        await t.page.keyboard.press('Enter');
        await t.page.waitForSelector('#register .rpos-stepper', { timeout: 10000 });
        await t.wait(900);
        await t.say(l('Lalabas ang mga item ng resibo. Alisin ang hindi isasauli.', 'The receipt\'s items come up. Remove the ones not returned.'), 'info');
        await t.point('#register tbody tr:first-child', { ms: 1400 });
        await t.unbox();
        await t.say(l('Ibabalik ang pera: pindutin ang <b>Magdagdag ng bayad</b>.', 'The cash goes back: press <b>Take payment</b>.'));
        await t.click('#add_payment_button', { after: 1300 });
        await t.say(l('Pindutin ang <b>Tapusin</b>.', 'Press <b>Finish sale</b>.'));
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say(l('Lalabas ang resibo ng return. Pindutin ang <b>Print</b>.', 'The return\'s receipt comes up. Press <b>Print</b>.'), 'success');
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.end(l('Tapos ang return!', 'The return is done!'));
    },
};
