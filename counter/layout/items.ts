/**
 * The layout checks' items: SKUs LP1 to LP8, names short and long, at
 * prices that include GST. The web counter's harness has the same list
 * (server/resources/js/test/layout/web.tsx).
 */
export const ITEMS = [
    ['Basmati rice 5 kg', '1006', '5.000', 55_000],
    ['Toor dal 1 kg', '0713', '5.000', 16_000],
    ['Cold-pressed groundnut oil, 1 litre pouch', '1508', '5.000', 24_000],
    ['Herbal shampoo 180 ml', '3305', '18.000', 18_500],
    ['Mint toothpaste 150 g', '3306', '18.000', 9_800],
    ['Masala tea 250 g', '0902', '5.000', 14_500],
    ['Washing powder 1 kg', '3402', '18.000', 12_000],
    ['Glucose biscuits 200 g', '1905', '18.000', 3_000],
].map(([name, hsn, rate, pricePaise], index) => ({
    id: `0194f3a0-0000-7000-8000-00000000010${index}`,
    sku: `LP${index + 1}`,
    name: name as string,
    hsn: hsn as string,
    rate: rate as string,
    pricePaise: pricePaise as number,
}));
