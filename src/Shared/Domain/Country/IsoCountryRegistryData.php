<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Country;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Authoritative static ISO 3166-1 alpha-2 / alpha-3 registry data (249 official ISO entries + XK Kosovo),
 * EU membership set, national postal code validation patterns, and folded multilingual alias mappings.
 *
 * @package App\Shared\Domain\Country
 */
final readonly class IsoCountryRegistryData
{
    /** @var array<string, string> Official ISO 3166-1 alpha-2 codes mapped to canonical English short names. */
    public const array ENGLISH_NAMES = [
        'AD' => 'Andorra', 'AE' => 'United Arab Emirates', 'AF' => 'Afghanistan', 'AG' => 'Antigua and Barbuda',
        'AI' => 'Anguilla', 'AL' => 'Albania', 'AM' => 'Armenia', 'AO' => 'Angola', 'AQ' => 'Antarctica',
        'AR' => 'Argentina', 'AS' => 'American Samoa', 'AT' => 'Austria', 'AU' => 'Australia', 'AW' => 'Aruba',
        'AX' => 'Aland Islands', 'AZ' => 'Azerbaijan', 'BA' => 'Bosnia and Herzegovina', 'BB' => 'Barbados',
        'BD' => 'Bangladesh', 'BE' => 'Belgium', 'BF' => 'Burkina Faso', 'BG' => 'Bulgaria', 'BH' => 'Bahrain',
        'BI' => 'Burundi', 'BJ' => 'Benin', 'BL' => 'Saint Barthelemy', 'BM' => 'Bermuda', 'BN' => 'Brunei',
        'BO' => 'Bolivia', 'BQ' => 'Caribbean Netherlands', 'BR' => 'Brazil', 'BS' => 'Bahamas', 'BT' => 'Bhutan',
        'BV' => 'Bouvet Island', 'BW' => 'Botswana', 'BY' => 'Belarus', 'BZ' => 'Belize', 'CA' => 'Canada',
        'CC' => 'Cocos (Keeling) Islands', 'CD' => 'Congo - Kinshasa', 'CF' => 'Central African Republic',
        'CG' => 'Congo - Brazzaville', 'CH' => 'Switzerland', 'CI' => 'Cote d\'Ivoire', 'CK' => 'Cook Islands',
        'CL' => 'Chile', 'CM' => 'Cameroon', 'CN' => 'China', 'CO' => 'Colombia', 'CR' => 'Costa Rica',
        'CU' => 'Cuba', 'CV' => 'Cape Verde', 'CW' => 'Curacao', 'CX' => 'Christmas Island', 'CY' => 'Cyprus',
        'CZ' => 'Czechia', 'DE' => 'Germany', 'DJ' => 'Djibouti', 'DK' => 'Denmark', 'DM' => 'Dominica',
        'DO' => 'Dominican Republic', 'DZ' => 'Algeria', 'EC' => 'Ecuador', 'EE' => 'Estonia', 'EG' => 'Egypt',
        'EH' => 'Western Sahara', 'ER' => 'Eritrea', 'ES' => 'Spain', 'ET' => 'Ethiopia', 'FI' => 'Finland',
        'FJ' => 'Fiji', 'FK' => 'Falkland Islands', 'FM' => 'Micronesia', 'FO' => 'Faroe Islands', 'FR' => 'France',
        'GA' => 'Gabon', 'GB' => 'United Kingdom', 'GD' => 'Grenada', 'GE' => 'Georgia', 'GF' => 'French Guiana',
        'GG' => 'Guernsey', 'GH' => 'Ghana', 'GI' => 'Gibraltar', 'GL' => 'Greenland', 'GM' => 'Gambia',
        'GN' => 'Guinea', 'GP' => 'Guadeloupe', 'GQ' => 'Equatorial Guinea', 'GR' => 'Greece',
        'GS' => 'South Georgia and South Sandwich Islands', 'GT' => 'Guatemala', 'GU' => 'Guam',
        'GW' => 'Guinea-Bissau', 'GY' => 'Guyana', 'HK' => 'Hong Kong', 'HM' => 'Heard and McDonald Islands',
        'HN' => 'Honduras', 'HR' => 'Croatia', 'HT' => 'Haiti', 'HU' => 'Hungary', 'ID' => 'Indonesia',
        'IE' => 'Ireland', 'IL' => 'Israel', 'IM' => 'Isle of Man', 'IN' => 'India',
        'IO' => 'British Indian Ocean Territory', 'IQ' => 'Iraq', 'IR' => 'Iran', 'IS' => 'Iceland',
        'IT' => 'Italy', 'JE' => 'Jersey', 'JM' => 'Jamaica', 'JO' => 'Jordan', 'JP' => 'Japan', 'KE' => 'Kenya',
        'KG' => 'Kyrgyzstan', 'KH' => 'Cambodia', 'KI' => 'Kiribati', 'KM' => 'Comoros',
        'KN' => 'Saint Kitts and Nevis', 'KP' => 'North Korea', 'KR' => 'South Korea', 'KW' => 'Kuwait',
        'KY' => 'Cayman Islands', 'KZ' => 'Kazakhstan', 'LA' => 'Laos', 'LB' => 'Lebanon', 'LC' => 'Saint Lucia',
        'LI' => 'Liechtenstein', 'LK' => 'Sri Lanka', 'LR' => 'Liberia', 'LS' => 'Lesotho', 'LT' => 'Lithuania',
        'LU' => 'Luxembourg', 'LV' => 'Latvia', 'LY' => 'Libya', 'MA' => 'Morocco', 'MC' => 'Monaco',
        'MD' => 'Moldova', 'ME' => 'Montenegro', 'MF' => 'Saint Martin', 'MG' => 'Madagascar',
        'MH' => 'Marshall Islands', 'MK' => 'North Macedonia', 'ML' => 'Mali', 'MM' => 'Myanmar',
        'MN' => 'Mongolia', 'MO' => 'Macao', 'MP' => 'Northern Mariana Islands', 'MQ' => 'Martinique',
        'MR' => 'Mauritania', 'MS' => 'Montserrat', 'MT' => 'Malta', 'MU' => 'Mauritius', 'MV' => 'Maldives',
        'MW' => 'Malawi', 'MX' => 'Mexico', 'MY' => 'Malaysia', 'MZ' => 'Mozambique', 'NA' => 'Namibia',
        'NC' => 'New Caledonia', 'NE' => 'Niger', 'NF' => 'Norfolk Island', 'NG' => 'Nigeria', 'NI' => 'Nicaragua',
        'NL' => 'Netherlands', 'NO' => 'Norway', 'NP' => 'Nepal', 'NR' => 'Nauru', 'NU' => 'Niue',
        'NZ' => 'New Zealand', 'OM' => 'Oman', 'PA' => 'Panama', 'PE' => 'Peru', 'PF' => 'French Polynesia',
        'PG' => 'Papua New Guinea', 'PH' => 'Philippines', 'PK' => 'Pakistan', 'PL' => 'Poland',
        'PM' => 'Saint Pierre and Miquelon', 'PN' => 'Pitcairn Islands', 'PR' => 'Puerto Rico',
        'PS' => 'Palestine', 'PT' => 'Portugal', 'PW' => 'Palau', 'PY' => 'Paraguay', 'QA' => 'Qatar',
        'RE' => 'Reunion', 'RO' => 'Romania', 'RS' => 'Serbia', 'RU' => 'Russia', 'RW' => 'Rwanda',
        'SA' => 'Saudi Arabia', 'SB' => 'Solomon Islands', 'SC' => 'Seychelles', 'SD' => 'Sudan', 'SE' => 'Sweden',
        'SG' => 'Singapore', 'SH' => 'Saint Helena', 'SI' => 'Slovenia', 'SJ' => 'Svalbard and Jan Mayen',
        'SK' => 'Slovakia', 'SL' => 'Sierra Leone', 'SM' => 'San Marino', 'SN' => 'Senegal', 'SO' => 'Somalia',
        'SR' => 'Suriname', 'SS' => 'South Sudan', 'ST' => 'Sao Tome and Principe', 'SV' => 'El Salvador',
        'SX' => 'Sint Maarten', 'SY' => 'Syria', 'SZ' => 'Eswatini', 'TC' => 'Turks and Caicos Islands',
        'TD' => 'Chad', 'TF' => 'French Southern Territories', 'TG' => 'Togo', 'TH' => 'Thailand',
        'TJ' => 'Tajikistan', 'TK' => 'Tokelau', 'TL' => 'Timor-Leste', 'TM' => 'Turkmenistan', 'TN' => 'Tunisia',
        'TO' => 'Tonga', 'TR' => 'Turkey', 'TT' => 'Trinidad and Tobago', 'TV' => 'Tuvalu', 'TW' => 'Taiwan',
        'TZ' => 'Tanzania', 'UA' => 'Ukraine', 'UG' => 'Uganda', 'UM' => 'U.S. Outlying Islands',
        'US' => 'United States', 'UY' => 'Uruguay', 'UZ' => 'Uzbekistan', 'VA' => 'Vatican City',
        'VC' => 'Saint Vincent and the Grenadines', 'VE' => 'Venezuela', 'VG' => 'British Virgin Islands',
        'VI' => 'U.S. Virgin Islands', 'VN' => 'Vietnam', 'VU' => 'Vanuatu', 'WF' => 'Wallis and Futuna',
        'WS' => 'Samoa', 'XK' => 'Kosovo', 'YE' => 'Yemen', 'YT' => 'Mayotte', 'ZA' => 'South Africa',
        'ZM' => 'Zambia', 'ZW' => 'Zimbabwe',
    ];

    /** @var array<string, string> Official ISO 3166-1 alpha-3 codes mapped to alpha-2. */
    public const array ALPHA3_TO_ALPHA2 = [
        'AND' => 'AD', 'ARE' => 'AE', 'AFG' => 'AF', 'ATG' => 'AG', 'AIA' => 'AI', 'ALB' => 'AL', 'ARM' => 'AM',
        'AGO' => 'AO', 'ATA' => 'AQ', 'ARG' => 'AR', 'ASM' => 'AS', 'AUT' => 'AT', 'AUS' => 'AU', 'ABW' => 'AW',
        'ALA' => 'AX', 'AZE' => 'AZ', 'BIH' => 'BA', 'BRB' => 'BB', 'BGD' => 'BD', 'BEL' => 'BE', 'BFA' => 'BF',
        'BGR' => 'BG', 'BHR' => 'BH', 'BDI' => 'BI', 'BEN' => 'BJ', 'BLM' => 'BL', 'BMU' => 'BM', 'BRN' => 'BN',
        'BOL' => 'BO', 'BES' => 'BQ', 'BRA' => 'BR', 'BHS' => 'BS', 'BTN' => 'BT', 'BVT' => 'BV', 'BWA' => 'BW',
        'BLR' => 'BY', 'BLZ' => 'BZ', 'CAN' => 'CA', 'CCK' => 'CC', 'COD' => 'CD', 'CAF' => 'CF', 'COG' => 'CG',
        'CHE' => 'CH', 'CIV' => 'CI', 'COK' => 'CK', 'CHL' => 'CL', 'CMR' => 'CM', 'CHN' => 'CN', 'COL' => 'CO',
        'CRI' => 'CR', 'CUB' => 'CU', 'CPV' => 'CV', 'CUW' => 'CW', 'CXR' => 'CX', 'CYP' => 'CY', 'CZE' => 'CZ',
        'DEU' => 'DE', 'DJI' => 'DJ', 'DNK' => 'DK', 'DMA' => 'DM', 'DOM' => 'DO', 'DZA' => 'DZ', 'ECU' => 'EC',
        'EST' => 'EE', 'EGY' => 'EG', 'ESH' => 'EH', 'ERI' => 'ER', 'ESP' => 'ES', 'ETH' => 'ET', 'FIN' => 'FI',
        'FJI' => 'FJ', 'FLK' => 'FK', 'FSM' => 'FM', 'FRO' => 'FO', 'FRA' => 'FR', 'GAB' => 'GA', 'GBR' => 'GB',
        'GRD' => 'GD', 'GEO' => 'GE', 'GUF' => 'GF', 'GGY' => 'GG', 'GHA' => 'GH', 'GIB' => 'GI', 'GRL' => 'GL',
        'GMB' => 'GM', 'GIN' => 'GN', 'GLP' => 'GP', 'GNQ' => 'GQ', 'GRC' => 'GR', 'SGS' => 'GS', 'GTM' => 'GT',
        'GUM' => 'GU', 'GNB' => 'GW', 'GUY' => 'GY', 'HKG' => 'HK', 'HMD' => 'HM', 'HND' => 'HN', 'HRV' => 'HR',
        'HTI' => 'HT', 'HUN' => 'HU', 'IDN' => 'ID', 'IRL' => 'IE', 'ISR' => 'IL', 'IMN' => 'IM', 'IND' => 'IN',
        'IOT' => 'IO', 'IRQ' => 'IQ', 'IRN' => 'IR', 'ISL' => 'IS', 'ITA' => 'IT', 'JEY' => 'JE', 'JAM' => 'JM',
        'JOR' => 'JO', 'JPN' => 'JP', 'KEN' => 'KE', 'KGZ' => 'KG', 'KHM' => 'KH', 'KIR' => 'KI', 'COM' => 'KM',
        'KNA' => 'KN', 'PRK' => 'KP', 'KOR' => 'KR', 'KWT' => 'KW', 'CYM' => 'KY', 'KAZ' => 'KZ', 'LAO' => 'LA',
        'LBN' => 'LB', 'LCA' => 'LC', 'LIE' => 'LI', 'LKA' => 'LK', 'LBR' => 'LR', 'LSO' => 'LS', 'LTU' => 'LT',
        'LUX' => 'LU', 'LVA' => 'LV', 'LBY' => 'LY', 'MAR' => 'MA', 'MCO' => 'MC', 'MDA' => 'MD', 'MNE' => 'ME',
        'MAF' => 'MF', 'MDG' => 'MG', 'MHL' => 'MH', 'MKD' => 'MK', 'MLI' => 'ML', 'MMR' => 'MM', 'MNG' => 'MN',
        'MAC' => 'MO', 'MNP' => 'MP', 'MTQ' => 'MQ', 'MRT' => 'MR', 'MSR' => 'MS', 'MLT' => 'MT', 'MUS' => 'MU',
        'MDV' => 'MV', 'MWI' => 'MW', 'MEX' => 'MX', 'MYS' => 'MY', 'MOZ' => 'MZ', 'NAM' => 'NA', 'NCL' => 'NC',
        'NER' => 'NE', 'NFK' => 'NF', 'NGA' => 'NG', 'NIC' => 'NI', 'NLD' => 'NL', 'NOR' => 'NO', 'NPL' => 'NP',
        'NRU' => 'NR', 'NIU' => 'NU', 'NZL' => 'NZ', 'OMN' => 'OM', 'PAN' => 'PA', 'PER' => 'PE', 'PYF' => 'PF',
        'PNG' => 'PG', 'PHL' => 'PH', 'PAK' => 'PK', 'POL' => 'PL', 'SPM' => 'PM', 'PCN' => 'PN', 'PRI' => 'PR',
        'PSE' => 'PS', 'PRT' => 'PT', 'PLW' => 'PW', 'PRY' => 'PY', 'QAT' => 'QA', 'REU' => 'RE', 'ROU' => 'RO',
        'SRB' => 'RS', 'RUS' => 'RU', 'RWA' => 'RW', 'SAU' => 'SA', 'SLB' => 'SB', 'SYC' => 'SC', 'SDN' => 'SD',
        'SWE' => 'SE', 'SGP' => 'SG', 'SHN' => 'SH', 'SVN' => 'SI', 'SJM' => 'SJ', 'SVK' => 'SK', 'SLE' => 'SL',
        'SMR' => 'SM', 'SEN' => 'SN', 'SOM' => 'SO', 'SUR' => 'SR', 'SSD' => 'SS', 'STP' => 'ST', 'SLV' => 'SV',
        'SXM' => 'SX', 'SYR' => 'SY', 'SWZ' => 'SZ', 'TCA' => 'TC', 'TCD' => 'TD', 'ATF' => 'TF', 'TGO' => 'TG',
        'THA' => 'TH', 'TJK' => 'TJ', 'TKL' => 'TK', 'TLS' => 'TL', 'TKM' => 'TM', 'TUN' => 'TN', 'TON' => 'TO',
        'TUR' => 'TR', 'TTO' => 'TT', 'TUV' => 'TV', 'TWN' => 'TW', 'TZA' => 'TZ', 'UKR' => 'UA', 'UGA' => 'UG',
        'UMI' => 'UM', 'USA' => 'US', 'URY' => 'UY', 'UZB' => 'UZ', 'VAT' => 'VA', 'VCT' => 'VC', 'VEN' => 'VE',
        'VGB' => 'VG', 'VIR' => 'VI', 'VNM' => 'VN', 'VUT' => 'VU', 'WLF' => 'WF', 'WSM' => 'WS', 'XKX' => 'XK',
        'YEM' => 'YE', 'MYT' => 'YT', 'ZAF' => 'ZA', 'ZMB' => 'ZM', 'ZWE' => 'ZW',
    ];

    /** @var array<string, bool> Canonical 27 European Union member states. */
    public const array EU_MEMBERS = [
        'AT' => true, 'BE' => true, 'BG' => true, 'CY' => true, 'CZ' => true, 'DE' => true, 'DK' => true,
        'EE' => true, 'ES' => true, 'FI' => true, 'FR' => true, 'GR' => true, 'HR' => true, 'HU' => true,
        'IE' => true, 'IT' => true, 'LT' => true, 'LU' => true, 'LV' => true, 'MT' => true, 'NL' => true,
        'PL' => true, 'PT' => true, 'RO' => true, 'SE' => true, 'SI' => true, 'SK' => true,
    ];

    private const string POSTAL_4D = '/^\d{4}$/';
    private const string POSTAL_5D = '/^\d{5}$/';
    private const string POSTAL_3_2D = '/^\d{3}\s?\d{2}$/';

    /** @var array<string, string> National postal code validation patterns for major jurisdictions. */
    public const array POSTAL_PATTERNS = [
        'AT' => self::POSTAL_4D, 'AU' => self::POSTAL_4D, 'BE' => self::POSTAL_4D, 'BG' => self::POSTAL_4D,
        'BR' => '/^\d{5}-?\d{3}$/', 'CA' => '/^[A-Z]\d[A-Z]\s?\d[A-Z]\d$/i', 'CH' => self::POSTAL_4D,
        'CY' => self::POSTAL_4D, 'CZ' => self::POSTAL_3_2D, 'DE' => self::POSTAL_5D, 'DK' => self::POSTAL_4D,
        'EE' => self::POSTAL_5D, 'ES' => self::POSTAL_5D, 'FI' => self::POSTAL_5D, 'FR' => self::POSTAL_5D,
        'GB' => '/^[A-Z]{1,2}\d[A-Z\d]?\s?\d[A-Z]{2}$/i', 'GR' => self::POSTAL_3_2D, 'HR' => self::POSTAL_5D,
        'HU' => self::POSTAL_4D, 'IE' => '/^[A-Z\d]{3}\s?[A-Z\d]{4}$/i', 'IT' => self::POSTAL_5D,
        'JP' => '/^\d{3}-?\d{4}$/', 'LI' => self::POSTAL_4D, 'LT' => '/^(?:LT-)?\d{5}$/i', 'LU' => self::POSTAL_4D,
        'LV' => '/^(?:LV-)?\d{4}$/i', 'NL' => '/^\d{4}\s?[A-Z]{2}$/i', 'NO' => self::POSTAL_4D,
        'PL' => '/^\d{2}-\d{3}$/', 'PT' => '/^\d{4}-\d{3}$/', 'RO' => '/^\d{6}$/', 'SE' => self::POSTAL_3_2D,
        'SI' => self::POSTAL_4D, 'SK' => self::POSTAL_3_2D, 'UA' => self::POSTAL_5D, 'US' => '/^\d{5}(?:-\d{4})?$/',
    ];

    /** @var array<string, string> Fast ASCII-folded multilingual country aliases (EN/PL/DE/FR/ES/native). */
    public const array COMMON_ALIASES = [
        'austria' => 'AT', 'osterreich' => 'AT', 'oesterreich' => 'AT',
        'belgium' => 'BE', 'belgia' => 'BE', 'belgien' => 'BE', 'belgique' => 'BE',
        'bulgaria' => 'BG', 'bulgarien' => 'BG',
        'canada' => 'CA', 'kanada' => 'CA',
        'switzerland' => 'CH', 'szwajcaria' => 'CH', 'schweiz' => 'CH', 'suisse' => 'CH',
        'china' => 'CN', 'chiny' => 'CN',
        'cyprus' => 'CY', 'cypr' => 'CY', 'zypern' => 'CY',
        'czechia' => 'CZ', 'czech republic' => 'CZ', 'czechy' => 'CZ', 'tschechien' => 'CZ', 'cesko' => 'CZ',
        'germany' => 'DE', 'deutschland' => 'DE', 'niemcy' => 'DE',
        'denmark' => 'DK', 'dania' => 'DK', 'danemark' => 'DK', 'danmark' => 'DK',
        'estonia' => 'EE', 'estland' => 'EE', 'eesti' => 'EE',
        'spain' => 'ES', 'hiszpania' => 'ES', 'spanien' => 'ES', 'espana' => 'ES',
        'finland' => 'FI', 'finlandia' => 'FI', 'finnland' => 'FI', 'suomi' => 'FI',
        'france' => 'FR', 'francja' => 'FR', 'frankreich' => 'FR',
        'united kingdom' => 'GB', 'great britain' => 'GB', 'uk' => 'GB', 'england' => 'GB',
        'wielka brytania' => 'GB', 'vereinigtes konigreich' => 'GB', 'grossbritannien' => 'GB',
        'greece' => 'GR', 'grecja' => 'GR', 'griechenland' => 'GR', 'el' => 'GR',
        'croatia' => 'HR', 'chorwacja' => 'HR', 'kroatien' => 'HR', 'hrvatska' => 'HR',
        'hungary' => 'HU', 'wegry' => 'HU', 'ungarn' => 'HU', 'magyarorszag' => 'HU',
        'ireland' => 'IE', 'irlandia' => 'IE', 'irland' => 'IE',
        'iceland' => 'IS', 'islandia' => 'IS', 'island' => 'IS',
        'italy' => 'IT', 'wlochy' => 'IT', 'italien' => 'IT', 'italia' => 'IT',
        'japan' => 'JP', 'japonia' => 'JP',
        'south korea' => 'KR', 'korea poludniowa' => 'KR', 'republic of korea' => 'KR',
        'liechtenstein' => 'LI',
        'lithuania' => 'LT', 'litwa' => 'LT', 'litauen' => 'LT', 'lietuva' => 'LT',
        'luxembourg' => 'LU', 'luksemburg' => 'LU', 'luxemburg' => 'LU',
        'latvia' => 'LV', 'lotwa' => 'LV', 'lettland' => 'LV', 'latvija' => 'LV',
        'malta' => 'MT',
        'netherlands' => 'NL', 'holandia' => 'NL', 'niderlandy' => 'NL', 'niederlande' => 'NL', 'nederland' => 'NL',
        'norway' => 'NO', 'norwegia' => 'NO', 'norwegen' => 'NO', 'norge' => 'NO',
        'poland' => 'PL', 'polska' => 'PL', 'polen' => 'PL', 'rzeczpospolita polska' => 'PL',
        'portugal' => 'PT', 'portugalia' => 'PT',
        'romania' => 'RO', 'rumunia' => 'RO', 'rumanien' => 'RO',
        'sweden' => 'SE', 'szwecja' => 'SE', 'schweden' => 'SE', 'sverige' => 'SE',
        'slovenia' => 'SI', 'slowenia' => 'SI', 'slowenien' => 'SI', 'slovenija' => 'SI',
        'slovakia' => 'SK', 'slowacja' => 'SK', 'slowakei' => 'SK', 'slovensko' => 'SK',
        'turkey' => 'TR', 'turkiye' => 'TR', 'turcja' => 'TR',
        'ukraine' => 'UA', 'ukraina' => 'UA',
        'united arab emirates' => 'AE', 'uae' => 'AE', 'zjednoczone emiraty arabskie' => 'AE',
        'united states' => 'US', 'united states of america' => 'US', 'usa' => 'US',
        'stany zjednoczone' => 'US', 'vereinigte staaten' => 'US',
    ];
}
