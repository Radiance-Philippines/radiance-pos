<?php
declare(strict_types=1);

/*
 * tools/seed-demo-data.php: what the demo shop is made of (tools/seed-demo.php, #164). A pharmacy with two branches in
 * Bacolod, as it would look after three months on POS v3. People, items, customers and suppliers look real; every BIR
 * number (TIN, MIN, PTU, accreditation) is plainly SAMPLE, and every e-mail is @example.com (never delivered).
 * Nothing here is a real person, shop or company.
 */

/** The two branches: location name, opening hour, closing hour, how busy (Lacson = 1.0) */
const RPOS_DEMO_BRANCHES = [
    1 => ['name' => 'Lacson', 'open' => '07:00', 'close' => '22:00', 'busy' => 1.0, 'machine' => 'Lacson Counter 1', 'min' => 'SAMPLE-MIN-2600000101', 'serial' => 'SAMPLE-SN-LAC-0001'],
    2 => ['name' => 'Mandalagan', 'open' => '08:00', 'close' => '21:00', 'busy' => 0.6, 'machine' => 'Mandalagan Counter 1', 'min' => 'SAMPLE-MIN-2600000102', 'serial' => 'SAMPLE-SN-MAN-0001'],
];

/**
 * The people who work there (none of them can sign in: a password nobody knows). key => [first, last, role, branches,
 * gender, the e-mail's name]. Roles: manager, inventory, cashier. The owner is the shop's own admin (person 2).
 */
const RPOS_DEMO_PEOPLE = [
    'rose' => ['Rosario', 'Villanueva', 'manager', [1, 2], 'F', 'rose.villanueva'],
    'mark' => ['Mark Anthony', 'Reyes', 'inventory', [1, 2], 'M', 'mark.reyes'],
    'ana' => ['Ana Marie', 'Santos', 'cashier', [1], 'F', 'ana.santos'],
    'benjie' => ['Benjie', 'Cruz', 'cashier', [1], 'M', 'benjie.cruz'],
    'carla' => ['Carla Mae', 'Lim', 'cashier', [2], 'F', 'carla.lim'],
    'dennis' => ['Dennis', 'Aquino', 'cashier', [2], 'M', 'dennis.aquino'],
    'joy' => ['Joy', 'Bautista', 'cashier', [1, 2], 'F', 'joy.bautista'],
];

/** Who opens which shift at each branch: [Shift 1, Shift 2]; Joy relieves on each regular's day off (weekday 1 = Monday) */
/** Where each branch is (the time clock's spot, #173): Lacson Street and Mandalagan, Bacolod */
const RPOS_DEMO_SPOTS = [1 => [10.67652, 122.95093], 2 => [10.69301, 122.95602]];
/** The demo's own key for the time clock's QR (the demo keeps no secret: its sign-ins are public) */
const RPOS_DEMO_CLOCK_KEY = 'radiance-pos demo time clock';
const RPOS_DEMO_SHIFTS = [
    1 => ['ana', 'benjie'],
    2 => ['carla', 'dennis'],
];
const RPOS_DEMO_DAY_OFF = ['ana' => 3, 'benjie' => 2, 'carla' => 4, 'dennis' => 1];

/**
 * The suppliers: key => [company, contact first, last, VAT status (V/N), payee (C corporation / I individual), ATC,
 * the weekday they deliver (1 Monday .. 6 Saturday), address]
 */
const RPOS_DEMO_SUPPLIERS = [
    'vmd' => ['Visayas Medical Distributors Inc.', 'Grace', 'Tan', 'V', 'C', 'WC158', 1, '14 Araneta St., Bacolod City'],
    'ngt' => ['Negros Generics Trading', 'Ramon', 'Gatuslao', 'N', 'I', 'WI158', 3, '22 Burgos Ave., Bacolod City'],
    'wvp' => ['Western Visayas Pharma Corp.', 'Liza', 'Ong', 'V', 'C', 'WC158', 4, '8 Lopez Jaena St., Iloilo City'],
    'ins' => ['Island Nutrition Supply Corp.', 'Paolo', 'Yap', 'V', 'C', 'WC158', 2, '5 Circumferential Rd., Bacolod City'],
    'bbm' => ['Bacolod Baby & Mom Wholesale', 'Michelle', 'Sy', 'V', 'C', 'WC158', 5, '31 Hilado St., Bacolod City'],
    'pcd' => ['PureCare Personal Care Distribution Inc.', 'Arnel', 'Javellana', 'V', 'C', 'WC158', 2, '9 Rizal St., Bacolod City'],
    'meq' => ['MedEquip Philippines Supply Co.', 'Victor', 'Lacson', 'V', 'C', 'WC158', 4, '17 Magsaysay Ave., Bacolod City'],
    'gfg' => ['Golden Fields Grocery Wholesale', 'Nena', 'Ledesma', 'V', 'C', 'WC158', 6, '40 Gonzaga St., Bacolod City'],
];

/**
 * The items: key => [name, category, price, cost, supplier, weight (how often it is in a basket), quantity range a
 * customer buys, tax: 'vat' | 'exempt' (VAT-exempt from the start) | 'later' (charged VAT until the owner takes the
 * VAT-exempt suggestion, #101) | 'pending' (the suggestion still waiting)]
 */
const RPOS_DEMO_ITEMS = [
    // medicines (over the counter)
    'para500' => ['Paracetamol 500mg Tablet', 'MEDICINE', '5.50', '3.20', 'ngt', 60, [4, 20], 'vat'],
    'parasyr' => ['Paracetamol 250mg/5ml Syrup 60ml', 'MEDICINE', '65.00', '42.00', 'vmd', 14, [1, 1], 'vat'],
    'ibu200' => ['Ibuprofen 200mg Capsule', 'MEDICINE', '7.00', '4.20', 'ngt', 18, [4, 10], 'vat'],
    'mefen' => ['Mefenamic Acid 500mg Capsule', 'MEDICINE', '8.00', '4.50', 'ngt', 22, [4, 10], 'vat'],
    'cetir' => ['Cetirizine 10mg Tablet', 'MEDICINE', '12.00', '6.50', 'vmd', 16, [2, 10], 'vat'],
    'lorat' => ['Loratadine 10mg Tablet', 'MEDICINE', '14.00', '7.80', 'vmd', 10, [2, 10], 'vat'],
    'cold' => ['Phenylephrine + Chlorphenamine + Paracetamol Tablet', 'MEDICINE', '8.50', '5.00', 'vmd', 30, [4, 12], 'vat'],
    'carbo' => ['Carbocisteine 500mg Capsule', 'MEDICINE', '9.00', '5.40', 'ngt', 14, [6, 15], 'vat'],
    'ambrox' => ['Ambroxol 30mg Tablet', 'MEDICINE', '7.00', '4.00', 'ngt', 10, [6, 15], 'vat'],
    'dextro' => ['Dextromethorphan Syrup 60ml', 'MEDICINE', '120.00', '82.00', 'vmd', 8, [1, 1], 'vat'],
    'loper' => ['Loperamide 2mg Capsule', 'MEDICINE', '10.00', '5.80', 'ngt', 9, [2, 6], 'vat'],
    'ors' => ['Oral Rehydration Salts Sachet', 'MEDICINE', '18.00', '11.00', 'vmd', 8, [2, 6], 'vat'],
    'omep' => ['Omeprazole 20mg Capsule', 'MEDICINE', '15.00', '7.00', 'ngt', 15, [7, 30], 'vat'],
    'antacid' => ['Aluminum Hydroxide + Magnesium Hydroxide Tablet', 'MEDICINE', '9.00', '5.50', 'vmd', 10, [4, 10], 'vat'],
    'hyos' => ['Hyoscine Butylbromide 10mg Tablet', 'MEDICINE', '18.00', '11.00', 'vmd', 8, [2, 6], 'vat'],
    'salb' => ['Salbutamol 2mg Tablet', 'MEDICINE', '4.00', '2.20', 'ngt', 7, [10, 30], 'vat'],
    'salbneb' => ['Salbutamol 2.5mg Nebule', 'MEDICINE', '22.00', '13.00', 'wvp', 6, [5, 10], 'vat'],
    'betah' => ['Betahistine 16mg Tablet', 'MEDICINE', '18.00', '10.00', 'wvp', 5, [10, 30], 'vat'],
    'meclz' => ['Meclizine 25mg Tablet', 'MEDICINE', '9.00', '5.00', 'ngt', 5, [2, 6], 'vat'],
    'clotri' => ['Clotrimazole 1% Cream 10g', 'MEDICINE', '95.00', '62.00', 'vmd', 5, [1, 1], 'vat'],
    'hydroc' => ['Hydrocortisone 1% Cream 5g', 'MEDICINE', '85.00', '55.00', 'vmd', 4, [1, 1], 'vat'],
    'mupi' => ['Mupirocin 2% Ointment 15g', 'MEDICINE', '260.00', '180.00', 'wvp', 3, [1, 1], 'vat'],
    'povid' => ['Povidone-Iodine 10% Solution 60ml', 'MEDICINE', '110.00', '72.00', 'vmd', 5, [1, 1], 'vat'],
    'eyedrop' => ['Tetrahydrozoline Eye Drops 15ml', 'MEDICINE', '145.00', '98.00', 'vmd', 4, [1, 1], 'vat'],
    // medicines on prescription
    'amox' => ['Amoxicillin 500mg Capsule', 'MEDICINE', '9.00', '4.80', 'wvp', 16, [21, 21], 'vat'],
    'cefa' => ['Cefalexin 500mg Capsule', 'MEDICINE', '16.00', '9.00', 'wvp', 7, [21, 28], 'vat'],
    'coamox' => ['Co-Amoxiclav 625mg Tablet', 'MEDICINE', '48.00', '30.00', 'wvp', 6, [14, 14], 'vat'],
    'azith' => ['Azithromycin 500mg Tablet', 'MEDICINE', '85.00', '55.00', 'wvp', 4, [3, 3], 'vat'],
    'clopi' => ['Clopidogrel 75mg Tablet', 'MEDICINE', '25.00', '13.00', 'wvp', 6, [30, 30], 'vat'],
    // maintenance medicines: VAT-exempt by law (NIRC Sec. 109(1)(AA)); a few only after the owner's review (#101)
    'losar' => ['Losartan Potassium 50mg Tablet', 'MAINTENANCE', '14.00', '7.50', 'ngt', 24, [30, 60], 'exempt'],
    'amlo5' => ['Amlodipine 5mg Tablet', 'MAINTENANCE', '9.00', '4.20', 'ngt', 20, [30, 60], 'exempt'],
    'amlo10' => ['Amlodipine 10mg Tablet', 'MAINTENANCE', '12.00', '6.00', 'ngt', 10, [30, 30], 'exempt'],
    'metf' => ['Metformin Hydrochloride 500mg Tablet', 'MAINTENANCE', '5.00', '2.40', 'ngt', 22, [30, 90], 'exempt'],
    'insul' => ['Insulin Glargine 100 IU/mL Pen', 'MAINTENANCE', '1450.00', '1100.00', 'wvp', 2, [1, 2], 'exempt'],
    'atorv' => ['Atorvastatin 20mg Tablet', 'MAINTENANCE', '22.00', '11.00', 'wvp', 12, [30, 30], 'exempt'],
    'metop' => ['Metoprolol Tartrate 50mg Tablet', 'MAINTENANCE', '6.00', '3.20', 'ngt', 9, [30, 60], 'later'],
    'glicl' => ['Gliclazide 80mg Tablet', 'MAINTENANCE', '8.00', '4.50', 'ngt', 8, [30, 60], 'later'],
    'simva' => ['Simvastatin 20mg Tablet', 'MAINTENANCE', '12.00', '6.00', 'ngt', 7, [30, 30], 'later'],
    'telmi' => ['Telmisartan 40mg Tablet', 'MAINTENANCE', '24.00', '13.00', 'wvp', 6, [30, 30], 'later'],
    'rosuv' => ['Rosuvastatin 10mg Tablet', 'MAINTENANCE', '28.00', '15.00', 'wvp', 5, [30, 30], 'pending'],
    // vitamins
    'vitc' => ['Ascorbic Acid 500mg Capsule', 'VITAMINS', '8.00', '4.50', 'ins', 40, [10, 30], 'vat'],
    'vitczn' => ['Ascorbic Acid 500mg + Zinc Capsule', 'VITAMINS', '10.00', '6.00', 'ins', 22, [10, 30], 'vat'],
    'multi' => ['Multivitamins + Iron Capsule', 'VITAMINS', '9.00', '5.00', 'ins', 14, [10, 30], 'vat'],
    'vitb' => ['Vitamin B1 B6 B12 Tablet', 'VITAMINS', '12.00', '7.00', 'ins', 12, [10, 30], 'vat'],
    'ferrous' => ['Ferrous Sulfate + Folic Acid Tablet', 'VITAMINS', '5.00', '2.80', 'ins', 8, [30, 30], 'vat'],
    'calcium' => ['Calcium + Vitamin D3 Tablet', 'VITAMINS', '10.00', '6.00', 'ins', 7, [30, 30], 'vat'],
    'fishoil' => ['Fish Oil 1000mg Softgel', 'VITAMINS', '12.00', '7.00', 'ins', 6, [30, 30], 'vat'],
    'kidvit' => ["Children's Multivitamins Syrup 120ml", 'VITAMINS', '165.00', '115.00', 'ins', 9, [1, 1], 'vat'],
    'kidvitc' => ['Ascorbic Acid Syrup for Kids 120ml', 'VITAMINS', '140.00', '95.00', 'ins', 7, [1, 1], 'vat'],
    // babies
    'diaperm' => ['Baby Diapers Medium 24s', 'BABY CARE', '420.00', '330.00', 'bbm', 9, [1, 2], 'vat'],
    'diaperl' => ['Baby Diapers Large 22s', 'BABY CARE', '440.00', '345.00', 'bbm', 8, [1, 2], 'vat'],
    'wipes' => ['Baby Wipes 80s', 'BABY CARE', '95.00', '62.00', 'bbm', 10, [1, 2], 'vat'],
    'formula' => ['Infant Formula 0-6 Months 900g', 'BABY CARE', '980.00', '790.00', 'ins', 4, [1, 1], 'vat'],
    'growmilk' => ['Growing-Up Milk 1-3 Years 1.2kg', 'BABY CARE', '720.00', '575.00', 'ins', 5, [1, 1], 'vat'],
    'bpowder' => ['Baby Powder 100g', 'BABY CARE', '75.00', '48.00', 'bbm', 5, [1, 1], 'vat'],
    'bbath' => ['Baby Bath 200ml', 'BABY CARE', '145.00', '98.00', 'bbm', 4, [1, 1], 'vat'],
    'bottle' => ['Feeding Bottle 8oz', 'BABY CARE', '185.00', '120.00', 'bbm', 2, [1, 1], 'vat'],
    // personal care
    'iso500' => ['Isopropyl Alcohol 70% 500ml', 'PERSONAL CARE', '85.00', '58.00', 'pcd', 18, [1, 2], 'vat'],
    'ethyl250' => ['Ethyl Alcohol 70% 250ml', 'PERSONAL CARE', '55.00', '36.00', 'pcd', 12, [1, 2], 'vat'],
    'sanit' => ['Hand Sanitizer 60ml', 'PERSONAL CARE', '45.00', '28.00', 'pcd', 8, [1, 2], 'vat'],
    'tpaste' => ['Toothpaste 150g', 'PERSONAL CARE', '125.00', '92.00', 'pcd', 7, [1, 1], 'vat'],
    'tbrush' => ['Toothbrush Medium', 'PERSONAL CARE', '45.00', '28.00', 'pcd', 5, [1, 2], 'vat'],
    'soap' => ['Bath Soap 135g', 'PERSONAL CARE', '52.00', '38.00', 'pcd', 8, [1, 3], 'vat'],
    'shampsach' => ['Shampoo Sachet 12ml', 'PERSONAL CARE', '8.00', '5.50', 'pcd', 9, [2, 6], 'vat'],
    'shampoo' => ['Shampoo 180ml', 'PERSONAL CARE', '165.00', '120.00', 'pcd', 4, [1, 1], 'vat'],
    'deo' => ['Deodorant Roll-on 40ml', 'PERSONAL CARE', '115.00', '82.00', 'pcd', 4, [1, 1], 'vat'],
    'napkin' => ['Sanitary Napkin 8s', 'PERSONAL CARE', '48.00', '34.00', 'pcd', 9, [1, 2], 'vat'],
    'adultdiap' => ['Adult Diapers Large 10s', 'PERSONAL CARE', '480.00', '375.00', 'bbm', 5, [1, 2], 'vat'],
    'cbuds' => ['Cotton Buds 200s', 'PERSONAL CARE', '55.00', '35.00', 'pcd', 5, [1, 1], 'vat'],
    'cballs' => ['Cotton Balls 100s', 'PERSONAL CARE', '48.00', '30.00', 'pcd', 5, [1, 1], 'vat'],
    'petjelly' => ['Petroleum Jelly 50g', 'PERSONAL CARE', '65.00', '42.00', 'pcd', 4, [1, 1], 'vat'],
    'sunscr' => ['Sunscreen SPF50 50ml', 'PERSONAL CARE', '320.00', '230.00', 'pcd', 2, [1, 1], 'vat'],
    'repel' => ['Mosquito Repellent Lotion 50ml', 'PERSONAL CARE', '85.00', '56.00', 'pcd', 6, [1, 1], 'vat'],
    // medical supplies
    'mask50' => ['Face Mask 3-Ply 50s', 'MEDICAL SUPPLIES', '150.00', '98.00', 'meq', 9, [1, 1], 'vat'],
    'kn95' => ['KN95 Face Mask', 'MEDICAL SUPPLIES', '25.00', '14.00', 'meq', 7, [1, 5], 'vat'],
    'syringe' => ['Disposable Syringe 3ml', 'MEDICAL SUPPLIES', '12.00', '6.00', 'meq', 5, [1, 5], 'vat'],
    'bandage' => ['Adhesive Bandage Strips 100s', 'MEDICAL SUPPLIES', '160.00', '110.00', 'meq', 4, [1, 1], 'vat'],
    'gauze' => ['Gauze Pad 4x4 10s', 'MEDICAL SUPPLIES', '65.00', '40.00', 'meq', 5, [1, 2], 'vat'],
    'elastic' => ['Elastic Bandage 4in', 'MEDICAL SUPPLIES', '85.00', '55.00', 'meq', 3, [1, 1], 'vat'],
    'tape' => ['Micropore Tape 1in', 'MEDICAL SUPPLIES', '75.00', '48.00', 'meq', 4, [1, 1], 'vat'],
    'thermo' => ['Digital Thermometer', 'MEDICAL SUPPLIES', '180.00', '115.00', 'meq', 3, [1, 1], 'vat'],
    'strips' => ['Blood Glucose Test Strips 50s', 'MEDICAL SUPPLIES', '950.00', '720.00', 'meq', 2, [1, 1], 'vat'],
    'lancet' => ['Lancets 100s', 'MEDICAL SUPPLIES', '280.00', '190.00', 'meq', 2, [1, 1], 'vat'],
    'bpmon' => ['Digital Blood Pressure Monitor', 'MEDICAL SUPPLIES', '1850.00', '1350.00', 'meq', 1, [1, 1], 'vat'],
    'nebkit' => ['Nebulizer Kit (Mask and Tubing)', 'MEDICAL SUPPLIES', '220.00', '145.00', 'meq', 2, [1, 1], 'vat'],
    'preg' => ['Pregnancy Test Kit', 'MEDICAL SUPPLIES', '95.00', '55.00', 'meq', 3, [1, 1], 'vat'],
    'gloves' => ['Surgical Gloves Medium (Pair)', 'MEDICAL SUPPLIES', '18.00', '10.00', 'meq', 3, [1, 4], 'vat'],
    // drinks and snacks
    'water500' => ['Bottled Water 500ml', 'BEVERAGES', '20.00', '12.00', 'gfg', 30, [1, 3], 'vat'],
    'water1l' => ['Bottled Water 1L', 'BEVERAGES', '32.00', '20.00', 'gfg', 12, [1, 2], 'vat'],
    'electro' => ['Electrolyte Drink 500ml', 'BEVERAGES', '45.00', '32.00', 'gfg', 10, [1, 2], 'vat'],
    'chocmilk' => ['Chocolate Milk Drink 180ml', 'BEVERAGES', '30.00', '21.00', 'gfg', 6, [1, 3], 'vat'],
    'energy' => ['Energy Drink 250ml', 'BEVERAGES', '35.00', '24.00', 'gfg', 5, [1, 2], 'vat'],
    'coffee' => ['3-in-1 Coffee Sachet', 'BEVERAGES', '12.00', '8.50', 'gfg', 6, [2, 10], 'vat'],
    'cracker' => ['Crackers 10s Pack', 'SNACKS', '65.00', '48.00', 'gfg', 6, [1, 2], 'vat'],
    'biscuit' => ['Sandwich Biscuits 10s Pack', 'SNACKS', '72.00', '52.00', 'gfg', 5, [1, 2], 'vat'],
    'mints' => ['Mint Candy Roll', 'SNACKS', '25.00', '15.00', 'gfg', 6, [1, 3], 'vat'],
    'tissue' => ['Pocket Tissue 10s', 'HOUSEHOLD', '45.00', '30.00', 'gfg', 5, [1, 2], 'vat'],
    'battaa' => ['AA Battery 2s', 'HOUSEHOLD', '60.00', '40.00', 'gfg', 3, [1, 2], 'vat'],
];

/** The item kits: key => [name, discount %, [item key => quantity]] */
const RPOS_DEMO_KITS = [
    'firstaid' => ['First Aid Kit', 5, ['povid' => 1, 'gauze' => 1, 'tape' => 1, 'iso500' => 1, 'cballs' => 1]],
    'flu' => ['Flu Care Pack', 5, ['para500' => 10, 'cold' => 10, 'vitc' => 10, 'water500' => 1]],
    'newborn' => ['Newborn Starter Pack', 3, ['diaperm' => 1, 'wipes' => 1, 'bpowder' => 1, 'bbath' => 1]],
];

/**
 * The customers: [first, last, kind, city]. kind: '' a regular, 'SC' senior citizen, 'PWD', 'NAAC' (national athletes
 * and coaches), 'SP' (solo parent), 'company' (a company buyer; its name is the last field), 'wh' (a company that
 * withholds 1%). Regulars with a reward package are marked in RPOS_DEMO_SUKI.
 */
const RPOS_DEMO_CUSTOMERS = [
    ['Remedios', 'Santos', 'SC', 'Bacolod City'], ['Eduardo', 'Gonzaga', 'SC', 'Bacolod City'], ['Purificacion', 'Lopez', 'SC', 'Talisay City'],
    ['Florencio', 'Araneta', 'SC', 'Bacolod City'], ['Leonora', 'Yulo', 'SC', 'Bacolod City'], ['Teodoro', 'Montelibano', 'SC', 'Silay City'],
    ['Consolacion', 'Ledesma', 'SC', 'Bacolod City'], ['Rogelio', 'Hilado', 'SC', 'Bacolod City'], ['Natividad', 'Jalandoni', 'SC', 'Bacolod City'],
    ['Severino', 'Cuenca', 'SC', 'Bacolod City'], ['Milagros', 'Benedicto', 'SC', 'Talisay City'], ['Arsenio', 'Villareal', 'SC', 'Bacolod City'],
    ['Corazon', 'Tupas', 'SC', 'Bacolod City'], ['Ignacio', 'Javelosa', 'SC', 'Bacolod City'], ['Rosalinda', 'Escalante', 'SC', 'Bacolod City'],
    ['Juan', 'Dela Cruz', 'PWD', 'Bacolod City'], ['Marites', 'Garcia', 'PWD', 'Bacolod City'], ['Jerome', 'Salas', 'PWD', 'Talisay City'],
    ['Angelica', 'Ramos', 'PWD', 'Bacolod City'], ['Rodel', 'Pacheco', 'PWD', 'Bacolod City'], ['Carlo', 'Reyes', 'NAAC', 'Bacolod City'],
    ['Kristine', 'Abello', 'NAAC', 'Bacolod City'], ['Liza', 'Mendoza', 'SP', 'Bacolod City'], ['Jennifer', 'Alvarez', 'SP', 'Bacolod City'],
    ['Arlene', 'Domingo', 'SP', 'Silay City'],
    ['Maricel', 'Torres', '', 'Bacolod City'], ['Joseph', 'Uy', '', 'Bacolod City'], ['Kimberly', 'Chua', '', 'Bacolod City'],
    ['Ramil', 'Bacolod', '', 'Bacolod City'], ['Hazel', 'Ortiz', '', 'Talisay City'], ['Christian', 'Navarro', '', 'Bacolod City'],
    ['Patricia', 'Villanueva', '', 'Bacolod City'], ['Gerald', 'Soriano', '', 'Bacolod City'], ['Rachelle', 'Panganiban', '', 'Bacolod City'],
    ['Noel', 'Gamboa', '', 'Bacolod City'], ['Sheila', 'Magbanua', '', 'Bacolod City'], ['Ronaldo', 'Tan', '', 'Bacolod City'],
    ['Melanie', 'Fuentes', '', 'Silay City'], ['Dexter', 'Ybañez', '', 'Bacolod City'], ['Jocelyn', 'Robles', '', 'Bacolod City'],
    ['Alvin', 'Morales', '', 'Bacolod City'], ['Grace', 'Belmonte', '', 'Bacolod City'], ['Ferdinand', 'Lacson', '', 'Bacolod City'],
    ['Rowena', 'Castillo', '', 'Talisay City'], ['Marvin', 'Ignacio', '', 'Bacolod City'], ['Lorna', 'Quiambao', '', 'Bacolod City'],
    ['Jayson', 'Encarnacion', '', 'Bacolod City'], ['Cherry', 'Lagdameo', '', 'Bacolod City'], ['Ricardo', 'Mijares', '', 'Bacolod City'],
    ['Imelda', 'Cordova', '', 'Bacolod City'], ['Vincent', 'Arceo', '', 'Bacolod City'], ['Janice', 'Sarmiento', '', 'Bacolod City'],
    ['Edwin', 'Pascual', '', 'Silay City'], ['Mylene', 'Caballero', '', 'Bacolod City'], ['Ariel', 'Dimaculangan', '', 'Bacolod City'],
    ['Bernadette', 'Ocampo', '', 'Bacolod City'], ['Rey', 'Valderrama', '', 'Bacolod City'], ['Charmaine', 'Gallardo', '', 'Bacolod City'],
    ['Accounts', 'Payable', 'wh', 'Bacolod City', 'Riverside Family Clinic Corp.'],
    ['Purchasing', 'Office', 'company', 'Bacolod City', 'St. Joseph Learning Center'],
    ['HR', 'Department', 'wh', 'Bacolod City', 'Negros Sugar Agri Ventures Inc.'],
];

/** The regulars with a reward package (their index in RPOS_DEMO_CUSTOMERS => package name) */
const RPOS_DEMO_SUKI = [25 => 'Suki Gold', 26 => 'Suki Silver', 27 => 'Suki Gold', 28 => 'Suki Silver', 29 => 'Suki Silver', 31 => 'Suki Platinum',
    33 => 'Suki Silver', 35 => 'Suki Gold', 36 => 'Suki Silver', 39 => 'Suki Silver', 41 => 'Suki Gold', 44 => 'Suki Silver', 47 => 'Suki Platinum',
    0 => 'Suki Gold', 1 => 'Suki Silver', 3 => 'Suki Gold', 15 => 'Suki Silver'];
/** The packages: name => points per ₱100 */
const RPOS_DEMO_PACKAGES = ['Suki Silver' => 1, 'Suki Gold' => 2, 'Suki Platinum' => 3];

/** The expense categories: key => [name, description] */
const RPOS_DEMO_EXPENSE_CATEGORIES = [
    'rent' => ['Rent', 'The branch space, every month'],
    'power' => ['Electricity', 'CENECO bill'],
    'water' => ['Water', 'BACIWA bill'],
    'net' => ['Internet and phone', 'Fiber and the shop phone'],
    'salary' => ['Salaries', 'Every 15th and end of the month'],
    'supplies' => ['Store supplies', 'Paper bags, receipt rolls, cleaning things'],
    'transpo' => ['Transportation', 'Deliveries, errands, pick-ups'],
    'repairs' => ['Repairs and maintenance', 'Aircon cleaning, lights, the door'],
    'permits' => ['Permits and fees', 'Business permit, sanitary permit, FDA'],
];

/** The owner's announcements: [day after the start, title, message, from: owner|rose] */
const RPOS_DEMO_NOTICES = [
    [0, 'Welcome to POS v3', "Starting today, all sales, receivings and cash counts go through POS v3. Please watch the tutorials for your work (Tutorials on the menu). Ask Ma'am Rose if anything is unclear.", 'owner'],
    [6, 'Cash count at every shift change', 'Count the drawer at the start and end of every shift, by denomination. If it is short or over, write why in the remark. No exceptions.', 'rose'],
    [13, 'SC and PWD discounts: always get the ID', 'Write the ID number and the name on every senior citizen and PWD sale. The BIR books need them. No ID, no discount.', 'owner'],
    [20, 'National Heroes Day hours', 'On Monday, August 25, both branches open at 9:00 AM and close at 6:00 PM.', 'rose'],
    [31, 'Maintenance medicines are now VAT-exempt', 'Metoprolol, Gliclazide, Simvastatin and Telmisartan are now sold without VAT, as the law says (NIRC Sec. 109). The new prices are on the shelf tags.', 'owner'],
    [38, 'Inventory count on September 30', 'We count all stock after closing on September 30. Mark will send the count sheets. Please stay 1 hour after your shift.', 'rose'],
    [45, 'New supplier for baby products', 'Bacolod Baby & Mom Wholesale now delivers every Friday. Check the DR against the items before you sign.', 'rose'],
    [54, 'Wear your ID at all times', 'Customers should always see your name. Please wear your company ID during your shift.', 'owner'],
    [63, 'Price update on vitamins', 'Some vitamin prices changed this week. Use the price the register shows; the shelf tags are being replaced.', 'rose'],
    [70, 'Get certified', 'Watch your tutorials to the end and take the exam to get your Certified Radiance badge. Ana and Carla are already certified!', 'owner'],
    [77, 'All Saints Day hours', 'On November 1, both branches open from 8:00 AM to 5:00 PM.', 'rose'],
    [84, 'Thank you, team', 'Three months on POS v3. Sales are up and our counts are cleaner than ever. Thank you for your hard work!', 'owner'],
];

/** The chat lines: [day after the start, time, from, to (a person key, or branch:1 / branch:2), text] */
const RPOS_DEMO_CHAT = [
    [0, '07:10', 'owner', 'branch:1', 'Good morning team! First day on POS v3. Let me know if anything is slow.'],
    [0, '08:15', 'carla', 'branch:2', 'Good morning po! Mandalagan is open. The register works fine.'],
    [0, '10:30', 'rose', 'mark', 'Mark, please check the Losartan stock at Mandalagan. It looks low.'],
    [0, '10:41', 'mark', 'rose', "Yes ma'am, I will move 10 boxes from Lacson tomorrow."],
    [2, '14:20', 'benjie', 'branch:1', 'Shift 2 is in. Drawer counted, all good.'],
    [5, '09:05', 'owner', 'rose', 'Rose, how were the sales last weekend?'],
    [5, '09:18', 'rose', 'owner', "Up by about 10%, sir. Saturday was busy at Lacson."],
    [9, '16:45', 'dennis', 'branch:2', 'We are out of Bottled Water 500ml here.'],
    [9, '16:52', 'mark', 'branch:2', '@Dennis Aquino noted, I will bring some from Lacson.'],
    [12, '11:00', 'rose', 'branch:1', 'Reminder: please write the ID number on every SC sale.'],
    [16, '13:30', 'joy', 'rose', "Ma'am, I can cover Ana's shift on Wednesday."],
    [16, '13:34', 'rose', 'joy', 'Thank you Joy!'],
    [22, '08:10', 'ana', 'branch:1', 'Good morning! Opening cash ₱2,000 counted.'],
    [27, '19:40', 'dennis', 'rose', "Ma'am, my drawer was short today. I counted twice."],
    [27, '19:55', 'rose', 'dennis', 'Please write it in the remark. We will check the sales tomorrow.'],
    [31, '09:00', 'owner', 'branch:1', 'The maintenance medicines are now VAT-exempt. Please check the new prices.'],
    [31, '09:02', 'owner', 'branch:2', 'The maintenance medicines are now VAT-exempt. Please check the new prices.'],
    [35, '15:15', 'mark', 'rose', "Ma'am, the supplier order for Visayas Medical is ready. Can you check?"],
    [35, '15:40', 'rose', 'mark', 'Looks good. Send it.'],
    [41, '10:05', 'carla', 'branch:2', 'A senior citizen asked if we have the BP monitor. Do we have stock?'],
    [41, '10:12', 'mark', 'branch:2', 'Yes, 2 pcs on the top shelf.'],
    [47, '17:30', 'owner', 'rose', 'Rose, please send me the September expenses when ready.'],
    [47, '17:41', 'rose', 'owner', 'Yes sir, I will send it tomorrow morning.'],
    [52, '12:20', 'benjie', 'mark', 'Kuya Mark, the Ascorbic Acid 500mg cost looks wrong on the last receiving.'],
    [52, '12:35', 'mark', 'benjie', 'Thanks, I will check the DR.'],
    [58, '08:30', 'rose', 'branch:2', 'Good morning Mandalagan! Please clean the shelves today.'],
    [60, '18:00', 'joy', 'branch:1', 'Inventory count sheets are done for Lacson.'],
    [64, '09:45', 'owner', 'mark', 'Mark, good job on the count. Only 3 differences this month.'],
    [69, '14:10', 'ana', 'branch:1', 'I passed the cashier exam!'],
    [69, '14:12', 'rose', 'branch:1', 'Congratulations Ana!'],
    [73, '20:30', 'dennis', 'branch:2', 'Closing now. Z-Reading printed.'],
    [78, '11:25', 'carla', 'rose', "Ma'am, a customer wants a quote for 10 First Aid Kits for their office."],
    [78, '11:40', 'rose', 'carla', 'Make the quote in the register (Quote mode) and print it for them.'],
    [83, '16:00', 'mark', 'branch:1', 'The Golden Fields delivery is here, checking the DR now.'],
    [86, '10:10', 'owner', 'branch:1', 'Thank you everyone for a great 3 months!'],
    [86, '10:11', 'owner', 'branch:2', 'Thank you everyone for a great 3 months!'],
];

/**
 * The recurring expenses (#167, Expenses > Recurring): key => [category key, what it is, amount to suggest in pesos (0:
 * typed each time), payment, days of the month, branch, days late it is recorded (0: the same day)]. Each is for its
 * branch (#211), but those of RPOS_DEMO_SHOP_WIDE, the whole shop's (the branch only says who records it).
 */
const RPOS_DEMO_RECURRING = [
    'rent1' => ['rent', 'Rent, Lacson branch', 35000, 'GCash', '1', 1, 1],
    'rent2' => ['rent', 'Rent, Mandalagan branch', 22000, 'GCash', '1', 2, 2],
    'net' => ['net', 'Fiber internet, both branches', 3398, 'GCash', '5', 1, 0],
    'power1' => ['power', 'Electricity (CENECO), Lacson', 0, 'Cash', '10', 1, 2],
    'power2' => ['power', 'Electricity (CENECO), Mandalagan', 0, 'Cash', '10', 2, 2],
    'water1' => ['water', 'Water (BACIWA), Lacson', 0, 'Cash', '12', 1, 3],
    'water2' => ['water', 'Water (BACIWA), Mandalagan', 0, 'Cash', '12', 2, 3],
    'pay1' => ['salary', 'Salaries, Lacson branch', 38500, 'Cash', '15,last', 1, 0],
    'pay2' => ['salary', 'Salaries, Mandalagan branch', 26000, 'Cash', '15,last', 2, 0],
];

/** The recurring expenses that are the whole shop's, no branch's (#211): the fiber internet of both branches */
const RPOS_DEMO_SHOP_WIDE = ['net'];
