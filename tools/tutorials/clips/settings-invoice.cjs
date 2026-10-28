// Quotes, invoices and work orders: turned on, and their numbers (#146; Taglish or English; config). Points only.
module.exports = {
    lead: { tl: 'Buksan ang quote, invoice at work order, at ang kanilang mga numero.', en: 'Turn on quotes, invoices and work orders, and their numbers.' },
    async run(t) {
        const l = t.l;
        await t.go('config/tab/invoice');
        await t.title(l('Quote, invoice at work order', 'Quotes, invoices and work orders'), l('Opisina · Mga setting · Invoice', 'Office · Configuration · Invoice'));
        await t.say(l('Sa tab na <b>Invoice</b>, i-check ang <b>Invoice</b> para makagawa ng quote at invoice sa Kahera.', 'On the <b>Invoice</b> tab, tick <b>Invoice</b> to make quotes and invoices at the register.'), 'info', { side: 'right', ms: 1800 });
        await t.point('input[type="checkbox"][name="invoice_enable"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang anyo ng numero ng <b>invoice</b>, gaya ng INV-0001.', 'The <b>invoice</b> number\'s form, like INV-0001.'), 'info', { side: 'right' });
        await t.point('[name="sales_invoice_format"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Ang numero ng <b>quote</b>.', 'The <b>quote</b> number.'), 'info', { side: 'right' });
        await t.point('[name="sales_quote_format"]', { ms: 1200 });
        await t.unbox();
        await t.say(l('<b>Work order</b>: para sa trabahong ginagawa muna bago bayaran.', '<b>Work order</b>: for work done first, paid later.'), 'info', { side: 'right', ms: 1600 });
        await t.point('input[type="checkbox"][name="work_order_enable"]', { ms: 1300 });
        await t.unbox();
        await t.say(l('Pindutin ang <b>I-submit</b>. Sa Kahera, piliin ang Quote o Invoice sa <b>Register Mode</b>.', 'Press <b>Submit</b>. At the register, choose Quote or Invoice in <b>Register Mode</b>.'), 'success', { side: 'right', ms: 1800 });
        await t.point('#submit_invoice', { ms: 1300 });
        await t.unbox();
        await t.end(l('Handa na ang quote at invoice!', 'Quotes and invoices are ready!'));
    },
};
