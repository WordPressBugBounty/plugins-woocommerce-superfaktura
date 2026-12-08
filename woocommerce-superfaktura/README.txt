=== SuperFaktura WooCommerce ===
Contributors: superfaktura, webikon, johnnypea, savione, kravco, martinkrcho
Tags: superfaktura, invoice, faktura, proforma, woocommerce
Requires at least: 4.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.66.0
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Connect your WooCommerce eShop with online invoicing system SuperFaktura.

== Description ==

SuperFaktura extension for WooCommerce enables you to create invoices using third-party online app SuperFaktura.

SuperFaktura is an online invoicing system for small business owners available in Slovakia ([superfaktura.sk](http://www.superfaktura.sk/)) and Czech Republic ([superfaktura.cz](http://www.superfaktura.cz/)).

Features, answers to frequently asked questions and news about the plugin (in Slovak) are on its website [superfaktura.2day.sk](https://superfaktura.2day.sk/).

Main features of SuperFaktura WooCommerce include:

* Automatically create invoices in SuperFaktura.
* Add fields for invoice details to WooCommerce Checkout form.
* Link to the invoice is added to
	* Customer notification email sent by WooCommerce
	* Order detail
	* WooCommerce My Account page
* Set your own rules, when proforma or real invoice should be generated. Want to send proforma invoice on order creation and real invoice after payment? We got that covered.
* Automatically create a credit note for every refund.
* Send invoices and credit notes to companies in Slovakia via Peppol (eFaktúra) through SuperFaktura, with the sending status in the order.
* Custom invoice numbering.

Created by [Ján Bočínec](http://bocinec.sk/) with the support of [Slovak WordPress community](http://wp.sk/) and [WordPress agency Webikon](http://www.webikon.sk/). Since 2017 maintained by [2day.sk](https://www.2day.sk/).

== External services ==

This plugin connects to the following external services.

**SuperFaktúra API** (moja.superfaktura.sk, moje.superfaktura.cz, meine.superfaktura.at, or the sandbox at sandbox.superfaktura.sk and sandbox.superfaktura.cz)

The plugin creates, updates and reads invoices, proforma invoices and credit notes in your SuperFaktúra account. It sends your API credentials and the order data needed for the document: the customer's billing and shipping details (including company IDs and VAT number), ordered items, prices, payment and shipping method. With every request it also sends the WordPress, WooCommerce, plugin and PHP versions and your shop's domain name. It connects when a document is created or regenerated (automatically on an order status change or a refund, or manually), when SuperFaktúra reports a paid invoice to your shop, when the PDF is attached to an email, and when you test the connection or open the plugin settings. When *Sending via Peppol* is enabled (SuperFaktura accounts in Slovakia), it also asks SuperFaktura to send invoices, credit notes and tax documents of companies from Slovakia via the Peppol network, and reads their sending status. SuperFaktura delivers them through its Peppol service provider. Terms of use: [superfaktura.sk](https://www.superfaktura.sk/podmienky-pouzivania/), [superfaktura.cz](https://www.superfaktura.cz/podminky-uzivani/). Privacy policy: [superfaktura.sk](https://www.superfaktura.sk/ochrana-sukromia/), [superfaktura.cz](https://www.superfaktura.cz/ochrana-soukromi/).

**VIES VAT number validation by the European Commission** (ec.europa.eu)

Only when "Validate VAT #" is enabled, the plugin sends the VAT number entered at checkout to VIES to check that it is valid. Service: [VIES](https://ec.europa.eu/taxation_customs/vies/). Privacy policy: [European Commission](https://commission.europa.eu/privacy-policy-websites-managed-european-commission_en).

**Plugin announcements by 2day.sk** (sf.2day.sk)

When "Announcements" is enabled in WooCommerce > Settings > SuperFaktura > Integration (enabled by default), the plugin downloads once a day a small file with announcements about SuperFaktura and this plugin (for example about eFaktúra), its signature and up to 4 images from https://sf.2day.sk/woocommerce/. The announcements are shown in the admin only to users who can manage WooCommerce, and each can be closed. The request contains no data about your shop, users or customers: the server receives only your server's IP address and the user agent "SuperFaktura-WooCommerce/" with the plugin version, as in any web request. The service is operated by 2day.sk, the maintainer of this plugin. Developers can also turn the download off with the filter `sf_remote_messages_enabled`.

== Installation ==

1. Upload the entire SuperFaktura folder *woocommerce-superfaktura* to the /wp-content/plugins/ directory (or use WordPress native installer in Plugins -> Add New Plugin). And activate the plugin through the 'Plugins' menu in WordPress.
2. Visit your SuperFaktura account and get an API key
3. Set your SuperFaktura Account Email and API key in *WooCommerce -> Settings -> SuperFaktura*

== Screenshots ==
Coming soon.

== Frequently Asked Questions ==

Answers to more questions, with the exact settings, are on the plugin website in Slovak: [superfaktura.2day.sk/podpora](https://superfaktura.2day.sk/podpora/).

= An invoice was not created. How do I find out why? =

Open *WooCommerce > Settings > SuperFaktura > API log*. Every attempt shows the answer of SuperFaktura, and the common errors come with an explanation of what to do. The plugin also warns you in the admin about documents it could not create. [More](https://superfaktura.2day.sk/podpora/#faktura-sa-nevytvorila)

= When is an invoice created? =

When the order reaches the status you choose for its payment method in *Invoice Creation*. Proforma invoices are set the same way. The setup wizard in *Tools* recommends a document and a status for each payment method. [More](https://superfaktura.2day.sk/podpora/#kedy-sa-faktura-vystavi)

= The customer paid by card, but the invoice is not marked as paid =

Whether an invoice is paid is decided only when the invoice is created. An invoice created in the Pending payment status stays unpaid after the payment. For card and payment gateway payments, create the invoice in the Processing status and add Processing to *Set invoice as paid in these order statuses*. [More](https://superfaktura.2day.sk/podpora/#neuhradena-po-platbe)

= The invoice is marked as paid although the customer has not paid yet =

An invoice is created as paid when the order is in one of the statuses in *Set invoice as paid in these order statuses*, or when *Create as paid* is checked for its payment method in *Invoice Creation*. [More](https://superfaktura.2day.sk/podpora/#uhradena-bez-platby)

= The company ID, tax ID and VAT number fields are missing in the checkout =

Enable *Add company billing fields to checkout* in *Integration*. The fields appear when the customer checks the option to buy as a company. In the classic checkout they are attached to the Company name field, so they are hidden when that field is hidden. [More](https://superfaktura.2day.sk/podpora/#firemne-polia)

= Reverse charge is not applied for a business from another EU country =

Enable *Validate VAT #* and *Remove VAT for EU businesses with a valid VAT #* in *Integration*. VAT is removed when the customer buys as a company, VIES confirms the VAT number and the billing country is another EU country than the store's. [More](https://superfaktura.2day.sk/podpora/#prenesenie-danovej-povinnosti)

= The invoice has no OSS flag =

Enable *OSS* in the *Invoice* section. A document is an OSS sale when the customer has no VAT number and the taxable country is another EU country than the store's. With OSS enabled, the order shows below the billing address whether its documents will be OSS sales and why. [More](https://superfaktura.2day.sk/podpora/#oss)

= Does the plugin send eFaktúra via Peppol? =

Yes, for SuperFaktura accounts in Slovakia. Enable *Sending via Peppol* in the *eFaktúra* section after you activate eFaktúra for your company in SuperFaktura. Invoices and credit notes of companies from Slovakia with a tax ID (DIČ) or VAT number then go via Peppol, other customers get documents as before. The state of each document is shown in the order. [More](https://superfaktura.2day.sk/novinky/verzia-1-61-0/)

= How do I create a credit note? =

Enable *Credit notes* in *Invoice Creation*. Every refund then gets its own credit note automatically, and the customer gets it in the WooCommerce refund e-mail. Without the setting, create a credit note with the link in the SuperFaktura box of the order. [More](https://superfaktura.2day.sk/podpora/#dobropis)

= The plugin stopped working and shows error 401 =

Check the API e-mail, API key and Company ID in *Authorization* and use *Test API connection*. The API e-mail must be the one you use to log in to SuperFaktura, the user must be an administrator there, and the SuperFaktura subscription must be active. [More](https://superfaktura.2day.sk/podpora/#chyba-401)

= Where can I find more information about SuperFaktura API? =

You can read more about SuperFaktura API integration at [superfaktura.sk/api](https://www.superfaktura.sk/api/).

== Changelog ==

= 1.66.0 (2026-12-08) =
* Nové: Sprievodca nastavením sa v kroku „Platby“ v časti „Automatické párovanie platieb prevodom“ opýta, či do tej istej firmy v SuperFaktúre vystavuje doklady aj iný e-shop. Ak odpoviete „Áno“, sprievodca nastaví „Spôsob automatického párovania“ na „Viac e-shopov v jednej firme“. Callback URL a Secret Key vtedy v SuperFaktúre nezadávate. Sprievodca sa to pýta len v obchode, v ktorom plugin ešte nie je nastavený.
* Oprava: Sprievodca nastavením ukáže v kroku „Platby“ časť „Automatické párovanie platieb prevodom“ aj vtedy, keď pri spôsobe platby vzniká len faktúra a nevzniká ako uhradená. Vtedy uloží aj Secret Key. V kroku „Zhrnutie“ pripomenie, že párovanie treba nastaviť v SuperFaktúre.
* Oprava: Ak obchod ešte nemá uložený Secret Key, sprievodca ukáže nový kľúč a po obnovení stránky ho nezmení. Do SuperFaktúry tak skopírujete ten istý kľúč, ktorý sprievodca uloží.
* Oprava: Sprievodca ukáže a uloží Secret Key aj v obchode, v ktorom doteraz všetky faktúry vznikali ako uhradené podľa nastavenia „Označiť faktúru ako uhradenú v týchto stavoch objednávky“. Urobí to, keď v kroku „Platby“ pri spôsobe platby vyberiete zálohovú faktúru alebo faktúru, ktorá nevzniká ako uhradená.
* Oprava: Ak sprievodca nenačíta zo SuperFaktúry logá, bankové účty alebo spôsoby úhrady a dodania, zobrazí chybu a tlačidlo „Skúsiť znova“. Uložené logo a bankový účet pritom nezmení.
* Oprava: Ak SuperFaktúra pri overení pripojenia odmietne Company ID, sprievodca zobrazí pod hlásením jej odpoveď s označením „Technická odpoveď“. Zistíte z nej napríklad, že firma neexistuje alebo k nej účet nemá prístup.
* Oprava: Ak v sprievodcovi zmeníte e-mail, krajinu účtu alebo nastavenie Sandbox, sprievodca overí pripojenie bez Company ID predchádzajúceho účtu.
* Oprava: Krok „Zhrnutie“ obsahuje skupinu „Doklady“ aj vtedy, keď v poli „Firma“ vyberiete inú firmu a pred načítaním jej údajov znova vyberiete pôvodnú. Ak sprievodca údaje inej firmy nenačíta, ponechá voľby pôvodnej firmy.
* Oprava: Pre dobierku s platbou kartou odporučí sprievodca to isté ako pre dobierku, teda faktúru pri stave „Vybavená“.
* Oprava: V sieti webov (multisite) ponúkne plugin sprievodcu aj na webe, ktorý vznikol po aktivácii pluginu pre celú sieť. Kým na webe nie je aktívny WooCommerce, plugin sprievodcu neponúkne.
* Zmena: Ak je obchod nastavený bez Company ID a účet má viac firiem, sprievodca ponúkne v poli „Firma“ voľbu „Predvolená firma účtu (terajšie nastavenie)“. Ak ju ponecháte, obchod vytvára doklady v tej istej firme ako doteraz.
* Zmena: Krok „Zhrnutie“ vysvetlí riadky „Faktúra pre objednávky bez spracovania“ a „Ručné vytváranie dokladov v objednávkach“. Zobrazí aj riadky „Secret Key“ a „Spôsob automatického párovania“, ak sprievodca tieto nastavenia ukladá.
* Zmena: Kým sprievodca ukladá nastavenia, neprejdete na iný krok. Ak je stránka otvorená príliš dlho, sprievodca neponúkne tlačidlo „Skúsiť znova“. Vtedy pomôže len obnovenie stránky.
* Zmena: Pole „Spôsob platby v SuperFaktúre“ v kroku „Platby“ má nový názov „Spôsob úhrady v SuperFaktúre“. Text pod poľom „Bankový účet na faktúrach“ hovorí, že obchod uvedie tento účet na dokladoch, ktoré vytvorí.

= 1.65.1 (2026-12-07) =
* Zmena: Odkaz „Odoslať aj tak“ v boxe Faktúry v objednávke sa volá „Odoslať napriek rozdielu“. Odošle cez Peppol doklad, ktorý zadržala kontrola súčtu.
* Zmena: Pri doklade, ktorý zadržala kontrola súčtu, sa odkaz „Odoslať cez Peppol“ volá „Skontrolovať znova“. Ak na odkaz kliknete, plugin porovná súčty ešte raz a doklad odošle, len ak sa zhodujú.

= 1.65.0 (2026-12-07) =
* Nové: Pred odoslaním cez Peppol plugin skontroluje, či sa súčet faktúry alebo dobropisu v SuperFaktúre zhoduje s objednávkou. Ak sa líši, plugin doklad neodošle a pridá poznámku do objednávky. Ak ide len o rozdiel zo zaokrúhlenia, odošlite doklad odkazom „Odoslať aj tak“ v boxe Faktúry v objednávke. Kontrolu vypnete v nastaveniach eFaktúry.
* Nové: Ak ste doklady cez Peppol odosielali už pred aktualizáciou, nastavenie Kontrola súčtu je po aktualizácii vypnuté. Odosielanie tak funguje ako doteraz. Na vypnutú kontrolu plugin upozorní v administrácii. Kontrolu zapnete v časti eFaktúra. Pred zapnutím skontrolujte zaokrúhľovanie podľa nasledujúceho bodu. Ak nastavenie Odosielanie cez Peppol zapnete až po aktualizácii, kontrola je zapnutá.
* Nové: Ak zadávate ceny bez DPH a v nastavení Spôsob zaokrúhľovania DPH máte vybrané Za celý dokument alebo Maloobchod (pre ceny s DPH), súčet faktúry v SuperFaktúre sa často líši od súčtu objednávky o cent. Zapnutá kontrola preto zadrží aj správne faktúry. Ak chcete kontrolu používať, vyberte v časti Faktúra v nastavení Spôsob zaokrúhľovania DPH možnosť Po položkách. Ak WooCommerce vo vašom obchode zaokrúhľuje daň pri medzisúčte (WooCommerce → Nastavenia → Daň → Zaokrúhľovanie), súčet faktúry sa pri niektorých objednávkach líši od súčtu objednávky o cent. Rozdiel vzniká pri každej možnosti nastavenia Spôsob zaokrúhľovania DPH. Doklad zadržaný pre takýto rozdiel odošlete odkazom „Odoslať aj tak“ v boxe Faktúry v objednávke.
* Nové: Filtrom sf_peppol_expected_total zmeníte súčet, s ktorým plugin porovnáva doklad pred odoslaním cez Peppol.
* Zmena: Ak plugin inštalujete nanovo a zadávate ceny bez DPH, v nastavení Spôsob zaokrúhľovania DPH je predvolene vybrané Po položkách. Plugin tak zaokrúhľuje DPH rovnako ako WooCommerce. Súčet faktúry sa preto zhoduje so súčtom objednávky. Existujúce inštalácie s cenami bez DPH si ponechajú doterajší spôsob. Ak ste ho nikdy nemenili, je to Za celý dokument. Uložený spôsob sa nezmení, ani keď neskôr vo WooCommerce prepnete medzi cenami s DPH a cenami bez DPH.
* Zmena: Možnosť Maloobchod (odporúčaný pre e-shopy) v nastavení Spôsob zaokrúhľovania DPH sa volá Maloobchod (pre ceny s DPH). Popis nastavenia uvádza, ktorý spôsob zvoliť pri cenách s DPH a ktorý pri cenách bez DPH.
* Zmena: Keď je zapnuté nastavenie Kontrola súčtu, plugin pri odoslaní faktúry alebo dobropisu cez Peppol spotrebuje dve volania API namiesto jedného. Hromadné akcie s oboma volaniami počítajú, keď overujú denný limit API.
* Zmena: Plugin zobrazuje chybové hlásenia v administrácii v jazyku administrácie. Odpoveď SuperFaktúry alebo servera a chybu pripojenia zobrazí pod hlásením v pôvodnom znení s označením Technická odpoveď. Správy v API logu zostávajú v angličtine.
* Zmena: Plugin volá filtre sf_discount_data a sf_fee_data pre každú sadzbu DPH zvlášť. Sadzbu odovzdá ako nový parameter. Filter sf_discount_data ju dostane ako tretí parameter, filter sf_fee_data ako štvrtý.
* Zmena: Plugin volá filter sf_refund_data aj pre dobropis na celú objednávku s vrátenými platbami. Pri vrátenej položke s DPH vo viacerých sadzbách ho volá pre každú sadzbu zvlášť.
* Oprava: Keď máte v nastavení Kupón v položkách na faktúre vybrané Spolu a zľavnené produkty majú rôzne sadzby DPH, plugin uvedie zľavu ako samostatnú položku pre každú sadzbu. Rekapitulácia DPH na doklade sa potom zhoduje s objednávkou. Doteraz mala celá zľava najvyššiu sadzbu DPH v objednávke.
* Oprava: Poplatok má na doklade sadzbu DPH, ktorú má v objednávke. Platí to aj pre sadzbu s desatinným miestom (napríklad 5,5 %), pre sadzbu krajiny zákazníka v režime OSS a pre poplatok, ktorý v objednávke nemá DPH. Doteraz plugin sadzbu poplatku zaokrúhľoval na celé percentá alebo ju bral z nastavení daní.
* Oprava: Keď doprava v objednávke nemá DPH, plugin ju uvedie na faktúre aj na dobropise bez DPH. Súčet dokladu bol správny aj doteraz. Rekapitulácia DPH však pri doprave uvádzala sadzbu, ktorá sa v obchode uplatňuje na dopravu.
* Oprava: Dobropis k vráteniu platby rozdelí vrátenú položku s DPH vo viacerých sadzbách na samostatné položky, jednu pre každú sadzbu. Viac sadzieb DPH má napríklad záporný poplatok, ktorý WooCommerce rozpočíta medzi produkty s rôznymi sadzbami.
* Oprava: Poplatok s DPH vo viacerých sadzbách rozdelí plugin na doklade na samostatné položky, jednu pre každú sadzbu. Doteraz mal celý poplatok jednu sadzbu vypočítanú ako priemer.
* Oprava: Ak je nastavenie Dobropisy vypnuté a objednávka má vrátené platby, dobropis vytvorený v boxe Faktúry má rovnaké položky ako dobropisy k jednotlivým vráteniam. Vrátená doprava, poplatky a sumy vrátené bez výberu položiek majú vlastnú sadzbu DPH. Súčet dobropisu sa rovná vrátenej sume.
* Oprava: Keď je zapnuté nastavenie Odpočítať refundovaný počet položiek na faktúre a objednávka má kupón, plugin na faktúre uplatní zľavu len na zostávajúce kusy. Faktúra uvádza zľavu pri každej položke v percentách.
* Oprava: Objednávky z verzií WooCommerce starších ako 3.7 a niektoré importované objednávky nemajú uložené sadzby DPH. Plugin pre ne vezme sadzbu z nastavení daní, ak DPH vypočítaná s touto sadzbou zodpovedá DPH v objednávke. Ak nezodpovedá, plugin doklad nevytvorí a do poznámky objednávky napíše, že ho treba vystaviť ručne v SuperFaktúre. Doteraz mali takéto doklady všetky položky bez DPH.
* Oprava: Keď vytvorenie dokladu zlyhá, ďalší pokus môžete spustiť hneď. Doteraz ho nastavenie Zabrániť duplicite dokumentov blokovalo do konca minúty.
* Oprava: Keď server nedovolí vytvoriť dočasný súbor, ktorý nastavenie Zabrániť duplicite dokumentov potrebuje, plugin uvedie príčinu a poradí, čo urobiť. Doteraz plugin hlásil, že požiadavka zlyhala pre súbežné API volania.
* Oprava: Keď pri automatickom párovaní platby zlyhá spojenie so SuperFaktúrou a opakovaná kontrola platby je už naplánovaná, API log uvedie, že kontrola je už naplánovaná. Doteraz uvádzal čas ďalšej kontroly, ktorú plugin nenaplánoval.
* Oprava: Opakovaná kontrola platby funguje aj so staršími verziami WooCommerce, ktoré obsahujú knižnicu Action Scheduler staršiu ako 3.3. Vo verziách pluginu 1.64.4 a 1.64.5 s nimi končila chybou PHP.

= 1.64.5 (2026-12-03) =
* Oprava: Keď pri automatickom párovaní platby zlyhá spojenie so SuperFaktúrou aj pri opakovanej kontrole, plugin platbu skontroluje znova o 30 a 60 minút. Ak zlyhá aj posledná kontrola, plugin pridá do poznámky objednávky upozornenie. Vo verzii 1.64.4 sa opakovanie po prvej kontrole zastavilo.
* Oprava: Nastavenie Zabrániť duplicite dokumentov nezapisuje do PHP logu varovanie, keď zablokuje súbežnú požiadavku.

= 1.64.4 (2026-12-03) =
* Oprava: Nastavenie Zopakovať neúspešné API volania na vytvorenie dokumentu nevytvorí doklad znova, keď zlyhá aj vyhľadanie dokladu v SuperFaktúre. Plugin vyhľadanie zopakuje pri ďalšom pokuse. Ak zlyhá aj posledný pokus, plugin upozorní, aby ste doklad skontrolovali v SuperFaktúre.
* Oprava: Keď zlyhá načítanie zálohovej faktúry zo SuperFaktúry, plugin faktúru nevytvorí. Nevznikne tak druhá faktúra popri tej, ktorú SuperFaktúra vystavila zo zaplatenej zálohovej faktúry.
* Oprava: Úprava dokladu skončí chybou, keď zlyhá jeho načítanie alebo zmazanie starých položiek. Doklad tak nemá položky dvakrát.
* Oprava: Úprava dokladu, ktorý bol v SuperFaktúre zmazaný, vytvorí nový doklad.
* Oprava: Opakovanie neúspešného API volania nevytvorí zálohovú faktúru ani faktúru pre objednávku, ktorá je medzitým zrušená, vrátená alebo neúspešná. Kým opakovanie čaká, plugin ten istý doklad nevytvorí inou cestou.
* Oprava: Opakovanie neúspešného API volania pre e-shop bez nastaveného číselníka hľadá doklad len v predvolenom číselníku firmy. Doklad iného e-shopu s rovnakým číslom objednávky nepripojí.
* Oprava: Opakovanie neúspešného API volania pripojí aj doklad s vlastným číslom dokladu. SuperFaktúra taký doklad vedie bez číselníka.
* Oprava: Keď pri automatickom párovaní platby zlyhá spojenie so SuperFaktúrou, plugin platbu skontroluje znova o 5, 30 a 60 minút.
* Oprava: Upozornenie na neúspešné vytvorenie dokladu uvádza číslo objednávky namiesto jej ID.

= 1.64.3 (2026-12-02) =
* Oprava: Nastavenie Zopakovať neúspešné API volania na vytvorenie dokumentu pripojí k objednávke len doklad s jej číslom objednávky, typom dokladu a číselníkom. Ak medzitým vznikol doklad s týmto číslom objednávky v inom číselníku, plugin druhý doklad nevytvorí a upozorní na to v poznámke objednávky.
* Oprava: Nastavenie Zabrániť duplicite dokumentov neblokuje doklady iného e-shopu na tom istom serveri.

= 1.64.2 (2026-11-26) =
* Zmena: Plugin je overený s WordPress 7.2.

= 1.64.1 (2026-11-25) =
* Oprava: Pregenerovaný dobropis odíde cez Peppol s aktuálnymi údajmi z objednávky.
* Oprava: Hromadné pregenerovanie počíta pri kontrole denného limitu API aj s odoslaním dobropisov cez Peppol.
* Zmena: Plugin je overený s WooCommerce 11.3.

= 1.64.0 (2026-11-22) =
* Nové: eFaktúra môže odísť hneď po vytvorení faktúry. V časti eFaktúra v poli Kedy odoslať eFaktúru vyberte Po vytvorení faktúry. Faktúra potom odíde hneď, keď ju plugin vytvorí automaticky alebo ju vytvoríte ručne v objednávke. Faktúra vytvorená v zrušenej, refundovanej alebo neúspešnej objednávke hneď neodíde. Faktúry, ktoré vznikli pred prepnutím na túto voľbu a ešte neodišli, odídu, keď objednávka prejde do stavu Vybavená.
* Zmena: Pole Stav objednávky v časti eFaktúra sa volá Kedy odoslať eFaktúru.

= 1.63.0 (2026-11-17) =
* Nové: Keď máte zapnuté odosielanie cez Peppol, odošlete faktúry viacerých objednávok naraz hromadnou akciou SuperFaktúra: odoslať faktúry cez Peppol (eFaktúra) v zozname objednávok. Plugin s faktúrou odošle aj jej dobropisy.
* Nové: Na weboch s HTTPS oznámi SuperFaktúra výsledok odoslania eFaktúry e-shopu sama. Plugin preto stav v SuperFaktúre overí už len raz, jeden deň po odoslaní.
* Nové: API log má stránkovanie a filter podľa objednávky, dátumu, typu požiadavky a chýb.
* Zmena: Keď SuperFaktúra vystaví faktúru z uhradenej zálohovej faktúry a e-shop sa o tom nedozvie, plugin ju pri vytváraní faktúry pripojí k objednávke a druhú nevytvorí.
* Zmena: Secret Key pre automatické párovanie už nemôžete uložiť prázdny. Ak je kľúč prázdny, nastavenia na to upozornia. Keď kľúč zmeníte, úhrady objednávok vytvorených predtým sa spárujú ešte 60 dní.
* Zmena: Keď je overovanie IČ DPH vo VIES vypnuté, pokladňa pri nepovinnom poli IČ DPH uvedie, že ho vyplní len firma registrovaná pre DPH. Ak predávate aj do iných krajín EÚ, sekcia Integrácia upozorní, že plugin označí prenesenie daňovej povinnosti aj pri neplatnom čísle.
* Zmena: Číselníky, logo a bankový účet majú v nastaveniach rovnaké názvy ako v sprievodcovi nastavením.
* Bezpečnosť: Oznámenia o úhrade s nesprávnym kľúčom ani opakované oznámenia nemíňajú denný limit API SuperFaktúry.

= 1.62.0 (2026-11-12) =
* Nové: Číselníky, logo a bankový účet vyberiete v nastaveniach podľa názvu zo zoznamu, aj v tabuľke Krajiny. Plugin ich načíta z vašej firmy v SuperFaktúre. Ak je v nastaveniach uložené ID, ktoré vo firme nie je, plugin na to upozorní.
* Zmena: Zrozumiteľnejšie slovenské texty v nastaveniach a správach pluginu.

= 1.61.0 (2026-11-10) =
* Nové: eFaktúra. Po zapnutí v novej časti eFaktúra plugin cez SuperFaktúru posiela faktúry a dobropisy firmám zo Slovenska cez Peppol. Faktúra odíde, keď objednávka dosiahne zvolený stav (predvolene Vybavená). Dobropis odíde hneď po vytvorení. Ak faktúra ešte neodišla, odíde pred ním. Firmu plugin rozpozná podľa DIČ alebo podľa IČ DPH, z ktorého DIČ doplní aj do faktúry. Stav odoslania uvidíte v boxe Faktúry a v poznámkach objednávky. Chyby plugin ukáže aj v upozornení na neúspešné doklady. eFaktúru ponúka aj sprievodca nastavením.
* Nové: Faktúra odoslaná cez Peppol sa už nemení, ani pri pregenerovaní. Opravuje sa dobropisom.
* Nové: Daňový doklad k prijatej platbe, ktorý SuperFaktúra vystaví po úhrade zálohovej faktúry, plugin pripojí k objednávke a firmám zo Slovenska ho odošle cez Peppol. Platí to pri zapnutom odosielaní cez Peppol a automatickom párovaní platieb.
* Nové: V nastaveniach eFaktúry si zvolíte, či e-maily objednávky prikladajú aj PDF dokladov odoslaných cez Peppol.
* Zmena: Aj dobropis na celú objednávku, ktorý vytvoríte v boxe Faktúry bez zapnutých automatických dobropisov, má dôvod opravy. Sú to dôvody zadané pri vráteniach platby, inak Vrátenie platby zákazníkovi alebo Zrušenie objednávky.
* Bezpečnosť: API log zobrazuje správy ako obyčajný text.

= 1.60.1 (2026-11-09) =
* Zmena: Spoľahlivejšie overenie IČ DPH vo VIES. Keď je VIES krátko preťažený, plugin overenie zopakuje a pri výpadku VIES pokladňa na overenie opakovane nečaká.
* Nové: Keď VIES nie je dostupný, plugin uzná IČ DPH, ktoré VIES potvrdil v posledných 30 dňoch. Ak také overenie nie je, IČ DPH zostane neoverené. Oba prípady plugin zapíše do poznámky objednávky.

= 1.60.0 (2026-11-03) =
* Nové: Dobropis automaticky pri každom vrátení platby. Po zapnutí nastavenia Dobropisy v časti Vytvorenie faktúry dostane každé vrátenie platby vo WooCommerce vlastný dobropis s dátumom a dôvodom vrátenia, so sumou presne podľa vrátenia a so sadzbami DPH z objednávky. Zákazník ho dostane v e-maile o vrátení platby namiesto faktúry a nájde ho aj v časti Môj účet. Keď zrušíte objednávku s faktúrou bez vrátenia platby, vznikne dobropis na celú faktúru.
* Oprava: Na dobropise na celú objednávku majú zľava a darčeková karta správne znamienko, takže jeho suma sedí s faktúrou.

= 1.59.2 (2026-10-19) =
* Zmena: Časť Pomoc v nastaveniach pluginu odkazuje na web pluginu superfaktura.2day.sk s funkciami, častými otázkami a novinkami a obsahuje údaje pre podporu na skopírovanie do e-mailu.

= 1.59.1 (2026-10-19) =
* Oprava: Príznak prenesenia daňovej povinnosti sa na faktúru dostane aj pri vypnutom nastavení Povoliť vlastné poznámky, napríklad na e-shope nastavenom len sprievodcom.

= 1.59.0 (2026-10-19) =
* Nové: Sprievodca nastavením po inštalácii prepojí obchod so SuperFaktúrou a odporučí nastavenia pre spôsoby platby a dopravy.
* Oprava: Vynechanie položky filtrom sf_item_data (vrátením null alebo false) už nevypíše varovanie PHP.

= 1.58.0 (2026-10-13) =
* Nové: Pri zapnutom OSS objednávka pod fakturačnou adresou ukazuje, či sa doklad vystaví v režime OSS a prečo.
* Nové: Dôležité oznamy o SuperFaktúre a plugine, napríklad o eFaktúre, priamo v administrácii.

= 1.57.0 (2026-10-08) =
* Nové: Nastavenie Stavy objednávky pre automatické párovanie: úhrada spárovaná v SuperFaktúre označí objednávku ako zaplatenú aj v ďalších zvolených stavoch, nielen v stave Čaká na platbu. Predvolené správanie sa nemení.
* Nové: Vysvetlenie častých chýb v API logu a v upozornení na neúspešné doklady. Nový filter sf_log_explanation.
* Bezpečnosť: Test API pripojenia je dostupný len pre správcov obchodu. Odkazy na vytvorenie a pregenerovanie dokladov v objednávke sú chránené pred zneužitím z iných stránok.

= 1.56.1 (2026-10-06) =
* Zmena: Informácia o povinnej eFaktúre od 1. 1. 2027 a o tom, ako sa na ňu pripraviť so SuperFaktúrou. Upravený text a obrázok.

= 1.56.0 (2026-10-06) =
* Nové: Informácia o eFaktúre, ktorá bude pre platiteľov DPH povinná od 1. 1. 2027, a o tom, ako sa na ňu pripraviť so SuperFaktúrou. Nový filter sf_show_efaktura_banner.
* Nové: Upozornenie v administrácii, keď sa doklad nepodarilo vytvoriť alebo aktualizovať v SuperFaktúre, s odkazmi na objednávky a API log. Nový filter sf_admin_document_errors.
* Nové: Jazyk faktúry podľa krajiny zákazníka, s nastaviteľným jazykom pre krajiny, ktorých jazyk SuperFaktúra nepodporuje. Nový filter sf_invoice_language_country_map.

= 1.55.3 (2026-09-29) =
* Zmena: Príznak OSS sa určuje podľa tej istej krajiny, z ktorej WooCommerce počíta DPH, nie vždy podľa fakturačnej adresy. Podľa nastavení dane je to dodacia alebo fakturačná adresa, pri osobnom odbere krajina obchodu. Nový filter sf_invoice_oss.

= 1.55.2 (2026-09-25) =
* Oprava: Strata názvu firmy a firemných údajov v predplatnom (WooCommerce Subscriptions) po zaplatení zlyhanej obnovy cez pokladňu. Pri úhrade obnovy sa firemné údaje predvyplnia z predplatného.
* Oprava: Zmena fakturačnej adresy v Môj účet s voľbou aktualizovať predplatné prenesie do predplatných aj IČO, DIČ a IČ DPH.
* Oprava: Firemné údaje z blokovej pokladne sa ukladajú aj do profilu zákazníka a zobrazujú sa v Môj účet.
* Oprava: Obnovovacia objednávka s firemnými údajmi, ale bez názvu firmy, doplní názov z predplatného alebo pôvodnej objednávky.

= 1.55.1 (2026-09-23) =
* Zmena: PDF faktúry v prílohe e-mailu sa volá rovnako ako pri stiahnutí zo SuperFaktúry, nie podľa interného ID dokladu.
* Nové: Filter sf_invoice_attachment_filename pre nastavenie vlastného názvu.

= 1.55.0 (2026-09-14) =
* Nové: Export, import a reset nastavení pluginu.

= 1.54.1 (2026-09-11) =
* Oprava: Chyba "Invalid API credentials" pri chýbajúcom Company ID v nastaveniach.

= 1.54.0 (2026-09-08) =
* Nové: Hromadné akcie v zozname objednávok: vystavenie faktúr, vystavenie zálohových faktúr a pregenerovanie existujúcich dokladov pre vybrané objednávky, so zobrazením priebehu spracovania.

= 1.53.8 (2026-08-19) =
* Opravené duplicitné zobrazenie firemných údajov v e-mailoch objednávky pri blokovej pokladni.

= 1.53.7 (2026-07-23) =
* Opravené ukladanie firemných údajov pri úprave WooCommerce Subscriptions predplatného v administrácii.
* Opravené upozornenie _load_textdomain_just_in_time (WordPress 6.7+).

= 1.53.6 (2026-07-22) =
* Opravená chyba v kompatibilite s pluginom WooCommerce Subscriptions.

= 1.53.5 (2026-07-21) =
* Pridaná podpora pre plugin WooCommerce PDF Product Vouchers.

= 1.53.4 (2026-07-21) =
* Automatické doplnenie firemných údajov (IČO, DIČ, IČ DPH a názov firmy) z polí uložených WooCommerce, ak ich staršia verzia pluginu pri blokovej pokladni do objednávky neuložila. Platí aj pre ručné pregenerovanie starších faktúr.
* Objednávky obnovenia predplatného (WooCommerce Subscriptions) si firemné údaje doplnia z predplatného alebo z pôvodnej objednávky.

= 1.53.3 (2026-07-21) =
* Opravené ukladanie firemných údajov (IČO, DIČ, IČ DPH a názov firmy) do objednávky a faktúry v blokovej pokladni pre prihlásených zákazníkov s predvyplnenými firemnými údajmi.

= 1.53.2 (2026-07-07) =
* Opravená chyba s odpočítaním DPH (prenesenie daňovej povinnosti) v klasickom WooCommerce Checkoute.

= 1.53.1 (2026-07-06) =
* Opravené automatické odpočítanie DPH (prenesenie daňovej povinnosti) na produkty a na dopravu vo WooCommerce Checkout blokoch, aj v reálnom čase počas vypĺňania objednávky. Za identifikovanie problému a doplnenie informácií, ktoré pomohli pri oprave, ďakujeme [@mattbosak](https://profiles.wordpress.org/mattbosak/).

= 1.53.0 (2026-06-29) =
* Pridané nastavenie pre automatické odpočítanie DPH (prenesenie daňovej povinnosti) pri zadaní platného IČ DPH overeného cez VIES pre firemného zákazníka z inej krajiny EÚ.
* Opravené spojenie s VIES na serveroch, kde overenie IČ DPH zlyhávalo s chybou "cURL error 56".

= 1.52.10 (2026-06-22) =
* Opravená chyba s prázdnym ID dokladu v prípade, ak API vráti odpoveď bez chyby, ale aj bez faktúry.

= 1.52.9 (2026-06-18) =
* Overovanie IČ DPH cez VIES sa pri zlyhaní spojenia s ec.europa.eu automaticky zopakuje cez HTTP/1.1.
* Nové nastavenie pre povolenie alebo zablokovanie objednávky pri nedostupnom VIES.

= 1.52.8 (2026-06-15) =
* Overovanie IČ DPH cez VIES neblokuje dokončenie objednávky, ak je služba VIES dočasne nedostupná. Blokuje sa iba potvrdené neplatné IČ DPH.

= 1.52.7 (2026-06-05) =
* Opravené zobrazenie voľby nákupu na firmu pri objednávkach z WooCommerce Checkout blokov v potvrdení objednávky, v e-mailoch a v zákazníckom účte

= 1.52.6 (2026-05-28) =
* Dodacia adresa sa odosiela aj v prípade, že sa zhoduje s fakturačnou adresou, ak je zapnutá možnosť Delivery Name "CompanyName - FirstName LastName"

= 1.52.5 (2026-05-27) =
* Citlivé hodnoty API Key a Secret Key sa už nevracajú cez WooCommerce settings REST API.
* API Key a Secret Key sa v administrácii zobrazujú ako password polia s možnosťou zobrazenia a kopírovania.

= 1.52.4 (2026-05-27) =
* Pridaný parameter $item do filtra sf_item_data pre prístup k aktuálnej položke objednávky

= 1.52.3 (2026-05-07) =
* Opravené ukladania firemných údajov v classic checkoute
* Doplnená kompatibilita s podtriedami WC_Order_Item_Tax pri spracovaní sadzieb DPH

= 1.52.2 (2026-05-05) =
* Opravené spracovanie firemných údajov pri classic aj block checkoute
* Upravené poradie firemných polí na IČO, DIČ a IČ DPH

= 1.52.1 (2026-04-15) =
* Kompatibilita s WordPress 7.0

= 1.52.0 (2026-03-16) =
* Opravené generovanie položiek faktúry pre zmazané produkty (bez SKU a popisu produktu, ktoré nie je možné zrekonštruovať z údajov objednávky)

= 1.51.0 (2026-03-16) =
* Pridaný filter sf_invoice_extras
* Pridaný action hook sf_before_invoice_create (spustí sa pred odoslaním faktúry cez API)
* Pridaný action hook sf_after_invoice_create (spustí sa po úspešnom vytvorení faktúry cez API)

= 1.50.4 (2026-03-12) =
* Opravená kontrola odlišnej dodacej adresy zákazníka

= 1.50.3 (2026-02-12) =
* Doplnené spracovanie štátu (state, nie country) vo fakturačnej a dodacej adrese zákazníka

= 1.50.2 (2026-02-10) =
* Opravené preklady do čestiny

= 1.50.1 (2026-01-20) =
* Doplnený filter sf_fee_data

= 1.50.0 (2026-01-13) =
* Pridaná podpora fakturácie na firmu pre WooCommerce Checkout blok

Kompletný zoznam zmien nájdete v súbore [changelog.txt](https://plugins.svn.wordpress.org/woocommerce-superfaktura/trunk/changelog.txt).
