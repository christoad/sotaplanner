<?php
/**
 * Seasonal bonus dates read by hand, for manuals the parser can't read on its own (dates that
 * differ by region, or wording outside the standard table). Each entry counts only while SOTA
 * still lists that exact file and version; when a new manual appears, the quarterly check logs
 * "NEEDS REVIEW" and those summits show "rules set by association" until this list is updated.
 * Regions: "*" = every bonus region of the association not listed separately. Dates "MM-DD".
 * Read 2027-01-01.
 */
return [
    // Portugal: sentence, not the table ("in the period of 1 December to 15 March")
    'CT'  => ['file' => 'ARM_CT_EN_v3.pdf', 'version' => '3.0', 'regions' => ['*' => ['12-01', '03-15']]],
    // Cuba: "First of December to the end of March"
    'CU'  => ['file' => 'ARM-CU.pdf', 'version' => '1.0', 'regions' => ['*' => ['12-01', '03-31']]],
    // Lebanon: "Seasonal Bonus December 1 to March 31"
    'OD'  => ['file' => 'ARM-Lebanon.pdf', 'version' => '1.0', 'regions' => ['*' => ['12-01', '03-31']]],
    // Quebec (French only): "du 1er décembre au 31 mars inclusivement"
    'VE2' => ['file' => 'ARM-VE2-French.pdf', 'version' => '9.0', 'regions' => ['*' => ['12-01', '03-31']]],
    // Minnesota: Northeast Dec 15 to Apr 15; Centralwest and Southeast Dec 15 to Apr 1
    'K0M' => ['file' => 'ARM-K0M.pdf', 'version' => '1.01', 'regions' => [
        'NE' => ['12-15', '04-15'], 'CW' => ['12-15', '04-01'], 'SE' => ['12-15', '04-01']]],
    // California: winter 1 Dec to 31 Mar (6,500 ft and up); deserts CD, ND, SD summer 15 Jun to 15 Sep
    'W6'  => ['file' => 'W6 2025 ARM 15Aug2025.pdf', 'version' => '3.7', 'regions' => [
        '*' => ['12-01', '03-31'], 'CD' => ['06-15', '09-15'], 'ND' => ['06-15', '09-15'], 'SD' => ['06-15', '09-15']]],
    // Arizona: winter 1 Dec to 1 Mar in AE AP CO CN CS GI GM GR NA; summer 1 Jun to 1 Sep elsewhere
    'W7A' => ['file' => 'ARM-W7-Arizona.pdf', 'version' => '5.0', 'regions' => [
        '*' => ['06-01', '09-01'], 'AE' => ['12-01', '03-01'], 'AP' => ['12-01', '03-01'], 'CO' => ['12-01', '03-01'],
        'CN' => ['12-01', '03-01'], 'CS' => ['12-01', '03-01'], 'GI' => ['12-01', '03-01'], 'GM' => ['12-01', '03-01'],
        'GR' => ['12-01', '03-01'], 'NA' => ['12-01', '03-01']]],
    // Nevada: winter 1 Dec to 31 Mar in EL EN ES NN TR WC WP; summer 1 Jun to 31 Aug in CK EM HU LN NS PC
    'W7N' => ['file' => 'ARM-W7-Nevada.pdf', 'version' => '1.1', 'regions' => [
        '*' => ['12-01', '03-31'], 'CK' => ['06-01', '08-31'], 'EM' => ['06-01', '08-31'], 'HU' => ['06-01', '08-31'],
        'LN' => ['06-01', '08-31'], 'NS' => ['06-01', '08-31'], 'PC' => ['06-01', '08-31']]],
    // New Mexico: region table says Winter or Summer; winter "1 January to 31 April" (sic, read as 30 April), summer 1 Jun to 30 Sep
    'W5N' => ['file' => 'ARM-W5-NewMexico.pdf', 'version' => '2.3', 'regions' => [
        '*' => ['01-01', '04-30'], 'AI' => ['06-01', '09-30'], 'BA' => ['06-01', '09-30'], 'BU' => ['06-01', '09-30'],
        'CB' => ['06-01', '09-30'], 'CD' => ['06-01', '09-30'], 'CN' => ['06-01', '09-30'], 'EL' => ['06-01', '09-30'],
        'FL' => ['06-01', '09-30'], 'HT' => ['06-01', '09-30'], 'MI' => ['06-01', '09-30'], 'MO' => ['06-01', '09-30'],
        'OR' => ['06-01', '09-30'], 'PL' => ['06-01', '09-30'], 'PO' => ['06-01', '09-30'], 'RO' => ['06-01', '09-30'],
        'SR' => ['06-01', '09-30']]],
    // New South Wales: 15 Jun to 14 Oct in CT SC SM ST SW; 1 Jul to 31 Aug in CW HU MN NT NW
    'VK2' => ['file' => 'ARM-VK2.pdf', 'version' => '1.02', 'regions' => [
        'CT' => ['06-15', '10-14'], 'SC' => ['06-15', '10-14'], 'SM' => ['06-15', '10-14'], 'ST' => ['06-15', '10-14'],
        'SW' => ['06-15', '10-14'], 'CW' => ['07-01', '08-31'], 'HU' => ['07-01', '08-31'], 'MN' => ['07-01', '08-31'],
        'NT' => ['07-01', '08-31'], 'NW' => ['07-01', '08-31']]],
    // Western Australia (heat): Central Goldfields 1 Dec to 28 Feb, Kimberleys 1 Oct to 31 Jan, Pilbara 15 Nov to 15 Mar
    'VK6' => ['file' => 'VK6 ARM.pdf', 'version' => '1.7', 'regions' => [
        'CG' => ['12-01', '02-28'], 'KI' => ['10-01', '01-31'], 'PI' => ['11-15', '03-15']]],
];
