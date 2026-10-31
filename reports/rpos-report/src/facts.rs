//! What the summary reports add up ("facts"), from live sales or from the roll-up tables: the same values either
//! way, so a report gives the same answer from both.
//!
//! A live sale line is a fact with n = 1; a roll-up row is the sum of the facts of a day (or of a month's days)
//! with the same keys. Every value is an exact decimal at a fixed scale, so adding facts in any grouping gives
//! the same sums; rounding (ROUND(SUM(...))), averages and percentages happen at report time, after the adding.
//! A fact keeps the first line it stands for in the reports' reading order (sale, item, line) wherever the report shows
//! the first row's text (a category's spelling, a tax's name, a payment type's spelling).

use crate::collate;
use crate::dec::Dec;
use crate::sales::{self, Loaded};
use crate::FxMap as HashMap;
use std::collections::BTreeMap;
use std::sync::Arc;

pub type Key3 = (i64, i64, i64);

/// A sale line (Summary_report's figures), keyed by its location, sale status and type, item, customer, employee
#[derive(Clone, Debug)]
pub struct LineFact {
    pub day: Arc<str>,
    pub location: i64,
    pub status: i64,
    pub sale_type: i64,
    pub item_id: i64,
    pub customer_id: Option<i64>,
    pub employee_id: i64,
    pub n: i64,
    pub sp: Dec,
    pub tax: Option<Dec>,
    pub adj: Option<Dec>,
    pub cost: Dec,
    pub qty: Dec,
    pub first: Key3,
}

/// Sales counted once: per location of their lines, and once with location None (COUNT(DISTINCT sale_id))
#[derive(Clone, Debug)]
pub struct SaleFact {
    pub day: Arc<str>,
    pub location: Option<i64>,
    pub status: i64,
    pub sale_type: i64,
    pub customer_id: Option<i64>,
    pub employee_id: i64,
    pub n: i64,
}

#[derive(Clone, Debug)]
pub struct DiscountFact {
    pub location: i64,
    pub status: i64,
    pub sale_type: i64,
    pub discount_type: i64,
    pub discount: Dec,
    pub n: i64,
    pub sum_discount: Dec,
    pub sum_price: Dec,
}

/// Summary_taxes, per percent text: the sales and the first row's tax name
#[derive(Clone, Debug)]
pub struct TaxGroupFact {
    pub ptext: String,
    pub n_sales: i64,
    pub first: Key3,
    pub name: Option<String>,
}

/// Summary_taxes, per exact percent (None: lines without a tax row): the two bases and the line taxes
#[derive(Clone, Debug)]
pub struct TaxRateFact {
    pub ptext: String,
    pub percent: Option<Dec>,
    pub n: i64,
    pub a: Dec,
    pub b: Dec,
    pub tax: Dec,
}

#[derive(Clone, Debug)]
pub struct SalesTaxFact {
    pub jurisdiction_id: Option<i64>,
    pub category_id: Option<i64>,
    pub amount: Dec,
    pub first_id: i64,
    pub first_rate: Dec,
}

/// Summary_payments, per completed sale's type
#[derive(Clone, Debug)]
pub struct PaySaleFact {
    pub sale_type: i64,
    pub n_sales: i64,
    pub amount: Dec,
    pub n_amount: i64,
    pub paid: Dec,
    pub refund: Dec,
    pub n_refund: i64,
    pub due: Dec,
}

/// Summary_payments, per sale type and payment type text (None: sales without a payment)
#[derive(Clone, Debug)]
pub struct PaymentFact {
    pub sale_type: i64,
    pub payment_type: Option<String>,
    pub n: i64,
    pub net: Dec,
    pub amount: Dec,
    pub refund: Dec,
    pub first: (i64, i64),
}

/// My Dashboard, per location (completed sales, any type)
#[derive(Clone, Debug)]
pub struct DashFact {
    pub location: i64,
    pub n: i64,
    pub base: Dec,
    pub sale: Dec,
}

/// Which facts a report needs
#[derive(Clone, Copy, Default, Debug)]
pub struct Kinds {
    pub lines: bool,
    pub sales: bool,
    pub discounts: bool,
    pub taxes: bool,
    pub sales_taxes: bool,
    pub payments: bool,
    pub dashboard: bool,
    /// the report adds its lines and sales only per day, location, sale status and type (no item, customer or
    /// employee): from the roll-ups it reads rollup_totals and the sale counts added up, a few rows per day
    pub coarse: bool,
}

impl Kinds {
    /// What the live read must bring for these facts
    pub fn need(&self) -> sales::Need {
        sales::Need {
            texts: false,
            taxes: self.lines || self.taxes,
            tax_names: self.taxes,
            pays: if self.payments { sales::Pays::All } else if self.lines { sales::Pays::Adjustments } else { sales::Pays::No },
            sales_taxes: self.sales_taxes || self.payments,
        }
    }

    pub fn all() -> Kinds {
        Kinds {
            lines: true,
            sales: true,
            discounts: true,
            taxes: true,
            sales_taxes: true,
            payments: true,
            dashboard: true,
            coarse: false,
        }
    }
}

#[derive(Default, Debug)]
pub struct Facts {
    pub lines: Vec<LineFact>,
    pub sales: Vec<SaleFact>,
    pub discounts: Vec<DiscountFact>,
    pub tax_groups: Vec<TaxGroupFact>,
    pub tax_rates: Vec<TaxRateFact>,
    pub sales_taxes: Vec<SalesTaxFact>,
    pub pay_sales: Vec<PaySaleFact>,
    pub payments: Vec<PaymentFact>,
    pub dashboard: Vec<DashFact>,
}

fn addd(a: &mut Dec, b: Dec) {
    *a = a.add(b);
}

fn addo(a: &mut Option<Dec>, b: Option<Dec>) {
    if let Some(b) = b {
        *a = Some(match a.take() {
            None => b,
            Some(x) => x.add(b),
        });
    }
}

/// The percent text of Summary_taxes: CONCAT(IFNULL(ROUND(percent, decimals), 0), '%')
pub fn percent_text(percent: Option<Dec>, decimals: u32) -> String {
    format!("{}%", percent.map(|p| p.round(decimals)).unwrap_or(Dec::zero().round(decimals)).text())
}

impl Facts {
    /// The facts of live sales (one per line, per sale, per tax row, per payment) as the report queries see them
    pub fn from_loaded(l: &Loaded, decimals: u32, kinds: Kinds) -> Facts {
        let mut f = Facts::default();
        let data = &l.data;
        if kinds.lines || kinds.sales || kinds.discounts || kinds.dashboard {
            let mut day_of: HashMap<i64, Arc<str>> = HashMap::default();
            for (id, h) in &data.heads {
                day_of.insert(*id, Arc::from(h.sale_time.get(..10).unwrap_or(&h.sale_time)));
            }
            let mut last_sale = i64::MIN;
            let mut locs: Vec<i64> = Vec::new();
            let mut sale_info: Option<(i64, i64, Option<i64>, i64)> = None;
            let flush = |f: &mut Facts, day: &Arc<str>, locs: &mut Vec<i64>, info: (i64, i64, Option<i64>, i64)| {
                locs.sort_unstable();
                locs.dedup();
                for loc in locs.iter().map(|l| Some(*l)).chain(std::iter::once(None)) {
                    f.sales.push(SaleFact {
                        day: day.clone(),
                        location: loc,
                        status: info.0,
                        sale_type: info.1,
                        customer_id: info.2,
                        employee_id: info.3,
                        n: 1,
                    });
                }
                locs.clear();
            };
            let mut last_day: Arc<str> = Arc::from("");
            for line in &data.lines {
                let day = day_of.get(&line.sale_id).cloned().unwrap_or_else(|| Arc::from(""));
                if kinds.lines {
                    f.lines.push(LineFact {
                        day: day.clone(),
                        location: line.location,
                        status: line.status,
                        sale_type: line.sale_type,
                        item_id: line.item_id,
                        customer_id: line.customer_id,
                        employee_id: line.employee_id,
                        n: 1,
                        sp: line.sp,
                        tax: line.tax.map(|t| t.tax),
                        adj: line.adj,
                        cost: line.cost(),
                        qty: line.q,
                        first: (line.sale_id, line.item_id, line.line),
                    });
                }
                if kinds.sales {
                    if line.sale_id != last_sale {
                        if let Some(info) = sale_info {
                            flush(&mut f, &last_day, &mut locs, info);
                        }
                        last_sale = line.sale_id;
                        last_day = day.clone();
                        sale_info = Some((line.status, line.sale_type, line.customer_id, line.employee_id));
                    }
                    locs.push(line.location);
                }
                if kinds.discounts && line.discount.signum() > 0 {
                    f.discounts.push(DiscountFact {
                        location: line.location,
                        status: line.status,
                        sale_type: line.sale_type,
                        discount_type: line.discount_type,
                        discount: line.discount,
                        n: 1,
                        sum_discount: line.discount,
                        sum_price: line.price,
                    });
                }
                if kinds.dashboard && line.status == 0 {
                    let hundred = Dec::new(100, 0);
                    let qp = line.q.mul(line.price);
                    let sale = qp.sub(qp.mul(line.discount.div(hundred, 4).unwrap()));
                    f.dashboard.push(DashFact { location: line.location, n: 1, base: line.cost(), sale });
                }
            }
            if kinds.sales {
                if let Some(info) = sale_info {
                    flush(&mut f, &last_day, &mut locs, info);
                }
            }
        }
        if kinds.taxes {
            // completed sales, every line with each of its tax rows (or none), in reading order
            let hundred = Dec::new(100, 0);
            let none: Vec<sales::TaxRow> = Vec::new();
            let mut groups: BTreeMap<String, (TaxGroupFact, Option<i64>)> = BTreeMap::new();
            let mut rates: BTreeMap<(String, Option<i128>), TaxRateFact> = BTreeMap::new();
            for line in &data.lines {
                if line.status != 0 {
                    continue;
                }
                let qp = line.q.mul(line.price);
                let price_pct = qp.sub(qp.mul(line.discount).div(hundred, 4).unwrap().round(decimals));
                let per_unit = line.q.mul(line.price.sub(line.discount));
                let per_line = qp.sub(line.discount);
                let a = if line.discount_type == 0 { price_pct } else { per_unit };
                let b = if line.discount_type == 0 { price_pct } else { per_line };
                let taxes = l.tax_rows.get(&(line.sale_id, line.item_id, line.line)).unwrap_or(&none);
                let rows: Vec<Option<&sales::TaxRow>> = if taxes.is_empty() { vec![None] } else { taxes.iter().map(Some).collect() };
                for t in rows {
                    let percent = t.map(|t| t.percent);
                    let ptext = percent_text(percent, decimals);
                    let g = groups.entry(ptext.clone()).or_insert_with(|| {
                        (
                            TaxGroupFact {
                                ptext: ptext.clone(),
                                n_sales: 0,
                                first: (line.sale_id, line.item_id, line.line),
                                name: t.map(|t| t.name.clone()),
                            },
                            None,
                        )
                    });
                    if g.1 != Some(line.sale_id) {
                        g.0.n_sales += 1;
                        g.1 = Some(line.sale_id);
                    }
                    let r = rates.entry((ptext.clone(), percent.map(|p| p.widen(4).v))).or_insert_with(|| TaxRateFact {
                        ptext: ptext.clone(),
                        percent,
                        n: 0,
                        a: Dec::new(0, 5),
                        b: Dec::new(0, 5),
                        tax: Dec::new(0, 4),
                    });
                    r.n += 1;
                    addd(&mut r.a, a);
                    addd(&mut r.b, b);
                    addd(&mut r.tax, t.map(|t| t.amount).unwrap_or(Dec::zero()));
                }
            }
            f.tax_groups = groups.into_values().map(|g| g.0).collect();
            f.tax_rates = rates.into_values().collect();
        }
        if kinds.sales_taxes {
            let mut m: BTreeMap<(Option<i64>, Option<i64>), SalesTaxFact> = BTreeMap::new();
            for t in &l.sales_taxes {
                match data.heads.get(&t.sale_id) {
                    Some(h) if h.status == 0 => {}
                    _ => continue,
                }
                let e = m.entry((t.jurisdiction_id, t.category_id)).or_insert_with(|| SalesTaxFact {
                    jurisdiction_id: t.jurisdiction_id,
                    category_id: t.category_id,
                    amount: Dec::new(0, 4),
                    first_id: t.id,
                    first_rate: t.rate,
                });
                addd(&mut e.amount, t.amount);
                if t.id < e.first_id {
                    e.first_id = t.id;
                    e.first_rate = t.rate;
                }
            }
            f.sales_taxes = m.into_values().collect();
        }
        if kinds.payments {
            // per completed sale: sale price + added taxes, payments, change, due (Summary_payments' temp tables)
            let mut added: HashMap<i64, Dec> = HashMap::default();
            for t in &l.sales_taxes {
                if t.tax_type == 1 {
                    let e = added.entry(t.sale_id).or_insert(Dec::new(0, 4));
                    *e = e.add(t.amount);
                }
            }
            let mut amount: HashMap<i64, Dec> = HashMap::default();
            for line in &data.lines {
                let e = amount.entry(line.sale_id).or_insert(Dec::new(0, 5));
                *e = e.add(line.sp);
            }
            let mut by_sale: HashMap<i64, Vec<&sales::PayRow>> = HashMap::default();
            for p in &l.pay_rows {
                by_sale.entry(p.sale_id).or_default().push(p);
            }
            let mut ids: Vec<(i64, i64)> =
                data.heads.iter().filter(|(_, h)| h.status == 0).map(|(id, h)| (*id, h.sale_type)).collect();
            ids.sort_unstable();
            let mut per_type: BTreeMap<i64, PaySaleFact> = BTreeMap::new();
            let mut pays: BTreeMap<(i64, Option<String>), PaymentFact> = BTreeMap::new();
            for (id, typ) in ids {
                let ta = amount.get(&id).map(|a| a.add(added.get(&id).copied().unwrap_or(Dec::zero())));
                let rows = by_sale.get(&id);
                let paid = rows
                    .map(|r| r.iter().filter(|p| p.adjustment == 0).fold(Dec::new(0, 2), |acc, p| acc.add(p.amount)))
                    .unwrap_or(Dec::new(0, 2));
                let refund = rows.map(|r| r.iter().fold(Dec::new(0, 2), |acc, p| acc.add(p.refund)));
                let e = per_type.entry(typ).or_insert_with(|| PaySaleFact {
                    sale_type: typ,
                    n_sales: 0,
                    amount: Dec::new(0, 5),
                    n_amount: 0,
                    paid: Dec::new(0, 2),
                    refund: Dec::new(0, 2),
                    n_refund: 0,
                    due: Dec::new(0, 5),
                });
                e.n_sales += 1;
                if let Some(a) = ta {
                    addd(&mut e.amount, a);
                    e.n_amount += 1;
                    let due = a.sub(paid);
                    if due.signum() > 0 {
                        addd(&mut e.due, due);
                    }
                }
                addd(&mut e.paid, paid);
                if let Some(r) = refund {
                    addd(&mut e.refund, r);
                    e.n_refund += 1;
                }
                match rows {
                    None => {
                        let p = pays.entry((typ, None)).or_insert_with(|| PaymentFact {
                            sale_type: typ,
                            payment_type: None,
                            n: 0,
                            net: Dec::new(0, 2),
                            amount: Dec::new(0, 2),
                            refund: Dec::new(0, 2),
                            first: (id, 0),
                        });
                        p.n += 1;
                    }
                    Some(rows) => {
                        for r in rows {
                            let p = pays.entry((typ, Some(r.payment_type.clone()))).or_insert_with(|| PaymentFact {
                                sale_type: typ,
                                payment_type: Some(r.payment_type.clone()),
                                n: 0,
                                net: Dec::new(0, 2),
                                amount: Dec::new(0, 2),
                                refund: Dec::new(0, 2),
                                first: (id, r.payment_id),
                            });
                            p.n += 1;
                            addd(&mut p.net, r.amount.sub(r.refund));
                            addd(&mut p.amount, r.amount);
                            addd(&mut p.refund, r.refund);
                            if (id, r.payment_id) < p.first {
                                p.first = (id, r.payment_id);
                            }
                        }
                    }
                }
            }
            f.pay_sales = per_type.into_values().collect();
            f.payments = pays.into_values().collect();
        }
        f
    }

    pub fn extend(&mut self, o: Facts) {
        self.lines.extend(o.lines);
        self.sales.extend(o.sales);
        self.discounts.extend(o.discounts);
        self.tax_groups.extend(o.tax_groups);
        self.tax_rates.extend(o.tax_rates);
        self.sales_taxes.extend(o.sales_taxes);
        self.pay_sales.extend(o.pay_sales);
        self.payments.extend(o.payments);
        self.dashboard.extend(o.dashboard);
    }

    /// The line facts added up per location, sale status and type only (what a rollup_totals row holds), in key
    /// order; item, customer and employee are 0 / None and `first` is the first of their first lines
    pub fn totals(&self) -> Vec<LineFact> {
        let mut t: BTreeMap<(i64, i64, i64), LineFact> = BTreeMap::new();
        for l in &self.lines {
            match t.entry((l.location, l.status, l.sale_type)) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    let mut x = l.clone();
                    x.item_id = 0;
                    x.customer_id = None;
                    x.employee_id = 0;
                    v.insert(x);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += l.n;
                    addd(&mut e.sp, l.sp);
                    addo(&mut e.tax, l.tax);
                    addo(&mut e.adj, l.adj);
                    addd(&mut e.cost, l.cost);
                    addd(&mut e.qty, l.qty);
                    if l.first < e.first {
                        e.first = l.first;
                    }
                }
            }
        }
        t.into_values().collect()
    }

    /// The facts added up per key (what a roll-up row holds): `day` keeps the lines' day (a day's roll-up) or takes
    /// the period given (a month)
    pub fn compact(self, period: &Arc<str>) -> Facts {
        let mut out = Facts::default();
        let mut lines: BTreeMap<(i64, i64, i64, i64, Option<i64>, i64), LineFact> = BTreeMap::new();
        for mut l in self.lines {
            l.day = period.clone();
            match lines.entry((l.location, l.status, l.sale_type, l.item_id, l.customer_id, l.employee_id)) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(l);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += l.n;
                    addd(&mut e.sp, l.sp);
                    addo(&mut e.tax, l.tax);
                    addo(&mut e.adj, l.adj);
                    addd(&mut e.cost, l.cost);
                    addd(&mut e.qty, l.qty);
                    if l.first < e.first {
                        e.first = l.first;
                    }
                }
            }
        }
        out.lines = lines.into_values().collect();
        let mut sales: BTreeMap<(Option<i64>, i64, i64, Option<i64>, i64), SaleFact> = BTreeMap::new();
        for mut s in self.sales {
            s.day = period.clone();
            sales.entry((s.location, s.status, s.sale_type, s.customer_id, s.employee_id)).and_modify(|e| e.n += s.n).or_insert(s);
        }
        out.sales = sales.into_values().collect();
        let mut disc: BTreeMap<(i64, i64, i64, i64, i128), DiscountFact> = BTreeMap::new();
        for d in self.discounts {
            match disc.entry((d.location, d.status, d.sale_type, d.discount_type, d.discount.widen(2).v)) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(d);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += d.n;
                    addd(&mut e.sum_discount, d.sum_discount);
                    addd(&mut e.sum_price, d.sum_price);
                }
            }
        }
        out.discounts = disc.into_values().collect();
        let mut tg: BTreeMap<String, TaxGroupFact> = BTreeMap::new();
        for g in self.tax_groups {
            match tg.entry(g.ptext.clone()) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(g);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n_sales += g.n_sales;
                    if g.first < e.first {
                        e.first = g.first;
                        e.name = g.name;
                    }
                }
            }
        }
        out.tax_groups = tg.into_values().collect();
        let mut tr: BTreeMap<(String, Option<i128>), TaxRateFact> = BTreeMap::new();
        for r in self.tax_rates {
            match tr.entry((r.ptext.clone(), r.percent.map(|p| p.widen(4).v))) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(r);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += r.n;
                    addd(&mut e.a, r.a);
                    addd(&mut e.b, r.b);
                    addd(&mut e.tax, r.tax);
                }
            }
        }
        out.tax_rates = tr.into_values().collect();
        let mut st: BTreeMap<(Option<i64>, Option<i64>), SalesTaxFact> = BTreeMap::new();
        for t in self.sales_taxes {
            match st.entry((t.jurisdiction_id, t.category_id)) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(t);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    addd(&mut e.amount, t.amount);
                    if t.first_id < e.first_id {
                        e.first_id = t.first_id;
                        e.first_rate = t.first_rate;
                    }
                }
            }
        }
        out.sales_taxes = st.into_values().collect();
        let mut ps: BTreeMap<i64, PaySaleFact> = BTreeMap::new();
        for p in self.pay_sales {
            match ps.entry(p.sale_type) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(p);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n_sales += p.n_sales;
                    addd(&mut e.amount, p.amount);
                    e.n_amount += p.n_amount;
                    addd(&mut e.paid, p.paid);
                    addd(&mut e.refund, p.refund);
                    e.n_refund += p.n_refund;
                    addd(&mut e.due, p.due);
                }
            }
        }
        out.pay_sales = ps.into_values().collect();
        let mut pm: BTreeMap<(i64, Option<String>), PaymentFact> = BTreeMap::new();
        for p in self.payments {
            match pm.entry((p.sale_type, p.payment_type.clone())) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(p);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += p.n;
                    addd(&mut e.net, p.net);
                    addd(&mut e.amount, p.amount);
                    addd(&mut e.refund, p.refund);
                    if p.first < e.first {
                        e.first = p.first;
                    }
                }
            }
        }
        out.payments = pm.into_values().collect();
        let mut dash: BTreeMap<i64, DashFact> = BTreeMap::new();
        for d in self.dashboard {
            match dash.entry(d.location) {
                std::collections::btree_map::Entry::Vacant(v) => {
                    v.insert(d);
                }
                std::collections::btree_map::Entry::Occupied(mut o) => {
                    let e = o.get_mut();
                    e.n += d.n;
                    addd(&mut e.base, d.base);
                    addd(&mut e.sale, d.sale);
                }
            }
        }
        out.dashboard = dash.into_values().collect();
        out
    }
}

/// A collation key for payment types and categories (used by the reports that merge facts)
pub fn ckey(s: &str) -> Vec<u16> {
    collate::key(s)
}
