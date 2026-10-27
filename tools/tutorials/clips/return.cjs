// Pag-return: Return mode, the receipt's number, the cash back, Complete
module.exports = {
    title: ['Paano mag-return', 'Kahera · Return (isinauli)'],
    async run(t) {
        // a sale to take back: the newest completed one the tutorial shop has
        await t.reset();
        await t.go('sales');
        await t.title('Paano mag-return', 'Kahera · Return (isinauli)');
        await t.say('Sa <b>Transaksyon</b>, piliin ang <b>Return (isinauli)</b>.', 'info', { side: 'left' });
        await t.click('#mode_form button:has-text("Resibo ng benta")', { after: 700 });
        await t.click('.dropdown-menu a:has-text("Return")', { after: 0 });
        await t.page.waitForSelector('#mode_form button:has-text("Return")', { timeout: 10000 });
        await t.wait(800);
        const receipt = t.newestSale();
        await t.say('I-type o i-scan ang numero ng resibo, gaya ng <b>' + receipt + '</b>.');
        await t.type('#item', receipt, { delay: 120, after: 1000 });
        await t.page.keyboard.press('Enter');
        await t.page.waitForSelector('#register .rpos-stepper', { timeout: 10000 });
        await t.wait(900);
        await t.say('Lalabas ang mga item ng resibo. Alisin ang hindi isasauli.', 'info');
        await t.point('#register tbody tr:first-child', { ms: 1400 });
        await t.unbox();
        await t.say('Ibabalik ang pera: pindutin ang <b>Magdagdag ng bayad</b>.');
        await t.click('#add_payment_button', { after: 1300 });
        await t.say('Pindutin ang <b>Tapusin</b>.');
        await t.click('#finish_sale_button', { after: 0 });
        await t.page.waitForURL(/sales\/receipt\//, { timeout: 15000 });
        await t.page.waitForSelector('#rpos-tut-print', { timeout: 8000 }).catch(() => {});
        await t.wait(500);
        await t.say('Lalabas ang resibo ng return. Pindutin ang <b>Print</b>.', 'success');
        await t.click('#rpos-tut-print-go', { ms: 1200, after: 0 });
        await t.page.waitForURL(/\/sales$/, { timeout: 15000 }).catch(() => {});
        await t.wait(600);
        await t.end('Tapos ang return!');
    },
};
