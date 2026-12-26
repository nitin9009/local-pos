# Hindi glossary

How the interface says things in Hindi (ADR 0019). The people using it are shop owners, cashiers, managers and accountants. Prefer the words they use at the counter and in Tally, usually English loanwords in Devanagari, over formal Sanskritised Hindi that reads like a government form.

Rules:
- Use the **Use** column in `lang/hi.json` and `lang/hi/*.php`. Don't use the **Avoid** column.
- Keep product and standard names in Latin script: GST, GSTIN, HSN/SAC, UPI, QR, TOTP, 2FA, PIN, Ctrl.
- Keep `:placeholders` exactly as in English (`TranslationsTest` checks this).
- Use the polite imperative for buttons and actions: करें, देखें, बदलें, जोड़ें.
- A native speaker reviews `hi.json` before customers see it. Change the glossary first, then the strings.
- The English text is the key, so a short word used in two meanings gets one Hindi. Give each meaning its own English key when one Hindi doesn't fit both ("Price basis", not "From", for where a price comes from). `tests/Fixtures/i18n/short-words.json` lists the words to watch, and `ShortWordsTest` fails when one turns up in a new file or its Hindi changes.

| English | Use | Avoid |
| --- | --- | --- |
| business (tenant) | व्यवसाय | टेनेंट, किरायेदार |
| supplier | सप्लायर | आपूर्तिकर्ता |
| customer | ग्राहक | उपभोक्ता |
| price list | प्राइस लिस्ट | मूल्य सूची |
| adjust (stock) | एडजस्ट | समायोजित |
| transfer (stock) | ट्रांसफ़र | स्थानांतरित |
| stock movement | स्टॉक मूवमेंट | स्टॉक की आवाजाही |
| unit, conversion | यूनिट, कन्वर्ज़न | इकाई, रूपांतरण |
| accountant | अकाउंटेंट | लेखाकार |
| ledger | लेजर | खाता बही |
| financial statements | फ़ाइनेंशियल स्टेटमेंट | वित्तीय विवरण |
| financial year | वित्त वर्ष | वित्तीय वर्ष |
| opening balance | ओपनिंग बैलेंस | प्रारंभिक शेष |
| entry, posted entry | एंट्री, पोस्ट की गई एंट्री | प्रविष्टि, दर्ज दस्तावेज़ |
| reverse (an entry) | रिवर्स करना | उलटना |
| bill | बिल | चालान (for a sales bill) |
| discount | छूट | रियायत |
| return (goods) | वापसी | प्रत्यावर्तन |
| register (a device) | रजिस्टर करना | पंजीकृत करना |
| deactivate | डीएक्टिवेट करना | निष्क्रिय करना |
| manage | मैनेज करना | प्रबंधित करना |
| two-factor sign-in, 2FA | टू-फ़ैक्टर साइन-इन | दो-चरणीय प्रमाणीकरण |
| authentication code | साइन-इन कोड | प्रमाणीकरण कोड |
| verify, verification | वेरिफ़ाई करना, वेरिफ़िकेशन | सत्यापित करना, सत्यापन |
| recovery code | रिकवरी कोड | पुनर्प्राप्ति कोड |
| platform administration | प्लेटफ़ॉर्म एडमिन | प्लेटफ़ॉर्म प्रशासन |
| release, update | अपडेट | संस्करण |
| edit window | बदलने की समय-सीमा | संपादन अवधि |
| notifications | नोटिफ़िकेशन | सूचनाएँ |
| menu, navigation | मेन्यू | नेविगेशन, सूची |
| invitation, invite | निमंत्रण, आमंत्रित करना | आमंत्रण-पत्र |
| owner (of a business) | मालिक | स्वामी |
| pending | पेंडिंग | लंबित |
| active (status) | चालू | सक्रिय |
| suspended | रोका गया | निलंबित |
| revoke | रद्द करना | निरस्त करना |
| device, counter | डिवाइस, काउंटर | उपकरण, पटल |
| sign-up code (for a device) | साइन-अप कोड | पंजीकरण कूट |
| approve, approval | मंज़ूर करना, मंज़ूरी | अनुमोदित करना, अनुमोदन |
| reject | अस्वीकार करना | ख़ारिज करना |
| key code (a device key's fingerprint) | पहचान कोड | फ़िंगरप्रिंट, कुंजी |
| PIN, temporary PIN | पिन, अस्थायी पिन | व्यक्तिगत पहचान संख्या |
| lock, unlock (a PIN) | लॉक, अनलॉक करना | ताला लगाना, खोलना |
| key storage | की कहाँ रखी है | कुंजी भंडारण |
| session (at the counter) | सेशन | सत्र |
| support, support access | सपोर्ट, सपोर्ट एक्सेस | सहायता पहुँच |
| read-only | सिर्फ़ देखना | केवल-पठन |
| write access | बदलाव की अनुमति | लेखन पहुँच |
| setting, default | सेटिंग, डिफ़ॉल्ट | विन्यास, पूर्वनिर्धारित |
| invoice, invoice number | इनवॉइस, इनवॉइस नंबर | बीजक, बीजक संख्या |
| running number (series) | चलता नंबर | क्रमांक |
| masters (units, tax rates, items) | मास्टर्स | मूल डेटा |
| tax rate | टैक्स रेट | कर दर |
| exempt, nil-rated, non-GST | टैक्स-मुक्त, निल-रेटेड, नॉन-GST | छूट (that is a discount), शून्य-दर |
| takes effect from, scheduled (a rate change) | से लागू, आगे से लागू | प्रभावी, अनुसूचित |
| archive | आर्काइव करना | संग्रहित करना |
| unit symbol (kg, pcs) | छोटा नाम | प्रतीक |
| item, variant | आइटम, वैरिएंट | वस्तु, मद, प्रकार |
| barcode, SKU | बारकोड, SKU | दंड-कूट |
| pack (box, carton) | पैक | पैकेट-इकाई |
| category, sub-category | कैटेगरी, सब-कैटेगरी | श्रेणी, उप-श्रेणी |
| brand | ब्रांड | ब्रांड-नाम, चिह्न |
| goods, service | सामान, सर्विस | माल, सेवा |
| sale price, MRP, cost | बिक्री कीमत, MRP, लागत | विक्रय मूल्य, अधिकतम खुदरा मूल्य |
| normal price, fixed price (on a price list) | सामान्य कीमत, तय कीमत | नियमित मूल्य, निर्धारित मूल्य |
| margin | मार्जिन | लाभांश |
| round (a price) | राउंड करना | पूर्णांकित करना |
| party (a customer or supplier) | पार्टी | पक्षकार |
| customer group | ग्राहक ग्रुप | ग्राहक समूह |
| GST registration: regular, composition, unregistered, consumer | रेगुलर, कंपोज़िशन, अनरजिस्टर्ड, कंज़्यूमर | नियमित, संरचना, अपंजीकृत, उपभोक्ता |
| SEZ unit, SEZ developer, overseas | SEZ यूनिट, SEZ डेवलपर, विदेशी | विशेष आर्थिक क्षेत्र इकाई |
| place of supply | प्लेस ऑफ़ सप्लाई | आपूर्ति का स्थान |
| credit limit, credit days | क्रेडिट लिमिट, क्रेडिट के दिन | उधार सीमा, साख अवधि |
| anonymise (a party) | पहचान मिटाना | अनामीकरण, गुमनाम करना |
| phone, email, address, PIN code | फ़ोन, ईमेल, पता, पिन कोड | दूरभाष, ई-डाक, डाक सूचक संख्या |
| account, chart of accounts | खाता, खातों का चार्ट | लेखा, लेखा-सूची |
| the books (of account) | हिसाब | बही-खाता, लेखा-पुस्तक |
| asset, liability, income, expense | एसेट, लायबिलिटी, इनकम, ख़र्च | परिसंपत्ति, देयता, आय, व्यय |
| group of accounts (Tally's names) | फ़िक्स्ड एसेट, संड्री डेटर्स, … | स्थायी संपत्ति, विविध देनदार |
| round-off | राउंड-ऑफ़ | पूर्णांकन |
| voucher, journal | वाउचर, जर्नल | प्रमाणक, रोज़नामचा |
| debit, credit (a voucher line); Dr, Cr after a balance | डेबिट, क्रेडिट | नामे, जमा |
| narration | नैरेशन | विवरण-टिप्पणी |
| post (to the books) | पोस्ट करना | प्रविष्ट करना |
| reported late | देर से रिपोर्ट | विलंबित सूचित |
| opening difference | ओपनिंग डिफ़रेंस | प्रारंभिक अंतर |
| closing balance | क्लोज़िंग बैलेंस | अंतिम शेष |
| trial balance | ट्रायल बैलेंस | तलपट |
| particulars (in a ledger) | विवरण | ब्यौरा, पार्टिकुलर्स |
| brought forward (from the page before) | पिछले पेज से आगे | अग्रेनीत |
| profit and loss | प्रॉफ़िट और लॉस | लाभ-हानि |
| stock, opening stock | स्टॉक, ओपनिंग स्टॉक | भंडार, प्रारंभिक भंडार |
| godown, main godown | गोदाम, मेन गोदाम | भंडारगृह, मुख्य भंडारगृह |
| stock in, stock out (on a voucher); In, Out (stock ledger columns) | आया, गया (":quantity आया", "आया (:unit)") | आवक, जावक, अंतर्वाह |
| stock summary, stock ledger | स्टॉक समरी, स्टॉक लेजर | भंडार सारांश, भंडार बही |
| on hand (stock) | स्टॉक में ("12 kg स्टॉक में") | हाथ में, उपलब्ध मात्रा |
| below zero (more went out than came in) | माइनस में | शून्य से कम, ऋणात्मक |
| quantity | मात्रा | परिमाण |
| rate (per unit), cost | रेट, लागत | दर, लागत मूल्य |
| stock adjustment | स्टॉक एडजस्टमेंट | भंडार समायोजन |
| write off (stock), written off | राइट-ऑफ़ | बट्टे खाते डालना, अपलिखित |
| write down (stock value), written down | राइट-डाउन | अवलिखित करना |
| write back (a write-down) | राइट-बैक | पुनर्लिखित करना |
| net realisable value (NRV) | बिक्री से मिलने वाली कीमत (NRV); "NRV" alone in tight spots, never in validation messages | शुद्ध वसूली योग्य मूल्य |
| cost of selling (for NRV) | बेचने का ख़र्च | विक्रय लागत |
| found extra (in a count) | ज़्यादा मिला | अधिशेष, आधिक्य |
| average cost | औसत लागत | भारित औसत मूल्य |
| expiry date, past its expiry | एक्सपायरी, एक्सपायरी निकल गई | समाप्ति तिथि, कालातीत |
| input tax credit (ITC) | इनपुट टैक्स क्रेडिट (ITC) | आगत कर साख |
| CA (chartered accountant) | CA | सनदी लेखाकार |
| note (on an entry) | नोट | टिप्पणी |
| import (from a file) | इम्पोर्ट | आयात |
| file, CSV file, template | फ़ाइल, CSV फ़ाइल, टेम्पलेट | संचिका, साँचा |
| upload | अपलोड करना | उद्भारण |
| column, line (of a file) | कॉलम, लाइन | स्तंभ, पंक्ति |
| record (one item or party in a file) | रिकॉर्ड | अभिलेख |
| skip (a record already there) | छोड़ना | परित्याग करना |
| shift (at a counter) | शिफ़्ट | पाली |
| float (cash at the start) | ओपनिंग कैश | प्रारंभिक नकद |
| drawer (cash drawer) | गल्ला | दराज़, नकद पेटिका |
| safe | तिजोरी | सुरक्षित कोष |
| take over (a shift) | सँभालना | अधिग्रहण करना |
| change (small notes and coins) | छुट्टे | रेज़गारी |
| change given (on a receipt) | लौटाए | शेष राशि |
| from, to (a date range) | से, तक | प्रारंभ तिथि, अंतिम तिथि |
| price basis (where a price comes from) | कीमत का आधार | मूल्य का स्रोत |
| no difference (a shift's count) | कोई अंतर नहीं | शून्य अंतर |
