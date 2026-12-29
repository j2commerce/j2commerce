<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/** Country and zone corrections for stores seeded by an older release; rows are never deleted or renumbered, because addresses, order infos and geozone rules reference them by id. */
final class ZoneDataHelper
{
    // Keyed by the first release that ships the entries, so each runs on one update only and a
    // zone the store later deletes or re-enables stays that way.
    //   rename: [zone id, country id, zone code, names shipped for the row, corrected name]
    //   recode: [zone id, country id, zone code, names shipped for the row, corrected code, corrected name]
    //   retire: [zone id, country id, zone code, names shipped for the row] — disabled, never deleted
    //   add:    [seed id, country id, zone code, name]
    private const CORRECTIONS = [
        '6.6.6' => [
            'rename' => [
                [3878, 105, 'FC', ['Forl'], 'Forlì-Cesena'],
                [3863, 105, 'CI', ['Carbonia-Iglesias'], 'Sulcis Iglesiente'],
                [3904, 105, 'OT', ['Olbia-Tempio'], 'Gallura Nord-Est Sardegna'],
            ],
            'recode' => [],
            'retire' => [],
            'add'    => [
                [4016, 101, 'ALB', 'Alborz'],
            ],
        ],
        '6.7.2' => [
            'rename' => [
                // Damaged or ambiguous names
                [3075, 203, 'W', ['Dalama'], 'Dalarna'],
                [201, 14, 'NOS', ['Nieder&ouml;esterreich', 'Niederöesterreich'], 'Niederösterreich'],
                [202, 14, 'OOS', ['Ober&ouml;esterreich', 'Oberöesterreich'], 'Oberösterreich'],
                [1064, 67, 'SA', ['Saaremaa (Kuessaare)'], 'Saaremaa (Kuressaare)'],
                [2066, 132, 'ZBG', ['Zebbug'], 'Zebbug (Malta)'],
                [2082, 132, 'ZEB', ['Zebbug'], 'Zebbug (Gozo)'],
                [2135, 136, 'CC', ['Cargados Cara#_ Shoals (Saint Brandon Islands)'], 'Cargados Carajos Shoals (Saint Brandon Islands)'],
                [677, 43, 'LI', ['Libertador General Bernardo O\'Hi'], 'Libertador General Bernardo O\'Higgins'],
                [679, 43, 'MA', ['Magallanes y de la Antartica Chi'], 'Magallanes y de la Antártica Chilena'],
                [3308, 214, 'SD', ['Sidi'], 'Sidi Bouzid'],
                [1073, 68, 'HR', ['Hariai'], 'Harari'],
                [1250, 80, 'RL', ['Racha Lechkhumi and Kvemo Svanet'], 'Racha-Lechkhumi and Kvemo Svaneti'],
                [1468, 98, 'HF', ['Hofuoborgarsvaeoi'], 'Höfuðborgarsvæðið'],
                [1469, 98, 'NE', ['Norourland eystra'], 'Norðurland eystra'],
                [1470, 98, 'NV', ['Norourland vestra'], 'Norðurland vestra'],
                [1471, 98, 'SL', ['Suourland'], 'Suðurland'],
                [1472, 98, 'SN', ['Suournes'], 'Suðurnes'],
                [1473, 98, 'VF', ['Vestfiroir'], 'Vestfirðir'],
                // Viet Nam, the 34 units of July 2025
                [3763, 230, 'CT', ['Can Tho'], 'Cần Thơ'],
                [3767, 230, 'DN', ['Da Nang'], 'Đà Nẵng'],
                [3774, 230, 'HP', ['Hai Phong'], 'Hải Phòng'],
                // Latvia, 43 municipalities and cities
                [1847, 117, 'JUR', ['Jurmala'], 'Jūrmala'],
            ],
            'recode' => [
                // Bulgaria
                [479, 33, '', ['Blagoevgrad'], '01', 'Blagoevgrad'],
                [480, 33, '', ['Burgas'], '02', 'Burgas'],
                [501, 33, '', ['Varna'], '03', 'Varna'],
                [502, 33, '', ['Veliko Tarnovo'], '04', 'Veliko Tarnovo'],
                [503, 33, '', ['Vidin'], '05', 'Vidin'],
                [504, 33, '', ['Vratza'], '06', 'Vratsa'],
                [482, 33, '', ['Gabrovo'], '07', 'Gabrovo'],
                [481, 33, '', ['Dobrich'], '08', 'Dobrich'],
                [484, 33, '', ['Kardjali'], '09', 'Kardzhali'],
                [485, 33, '', ['Kyustendil'], '10', 'Kyustendil'],
                [486, 33, '', ['Lovech'], '11', 'Lovech'],
                [487, 33, '', ['Montana'], '12', 'Montana'],
                [488, 33, '', ['Pazardjik'], '13', 'Pazardzhik'],
                [489, 33, '', ['Pernik'], '14', 'Pernik'],
                [490, 33, '', ['Pleven'], '15', 'Pleven'],
                [491, 33, '', ['Plovdiv'], '16', 'Plovdiv'],
                [492, 33, '', ['Razgrad'], '17', 'Razgrad'],
                [494, 33, '', ['Silistra'], '19', 'Silistra'],
                [495, 33, '', ['Sliven'], '20', 'Sliven'],
                [496, 33, '', ['Smolyan'], '21', 'Smolyan'],
                [498, 33, '', ['Sofia - town'], '22', 'Sofia (City)'],
                [497, 33, '', ['Sofia'], '23', 'Sofia (Province)'],
                [499, 33, '', ['Stara Zagora'], '24', 'Stara Zagora'],
                [500, 33, '', ['Targovishte'], '25', 'Targovishte'],
                [483, 33, '', ['Haskovo'], '26', 'Haskovo'],
                [493, 33, '', ['Shumen'], '27', 'Shumen'],
                [505, 33, '', ['Yambol'], '28', 'Yambol'],
                // France
                [3998, 73, 'FR-ARA', ['Auvergne-Rhône-Alpes'], 'ARA', 'Auvergne-Rhône-Alpes'],
                [3999, 73, 'FR-BFC', ['Bourgogne-Franche-Comté'], 'BFC', 'Bourgogne-Franche-Comté'],
                [4000, 73, 'FR-BRE', ['Bretagne'], 'BRE', 'Bretagne'],
                [4001, 73, 'FR-CVL', ['Centre-Val de Loire'], 'CVL', 'Centre-Val de Loire'],
                [4002, 73, 'FR-COR', ['Corse'], '20R', 'Corse'],
                [4003, 73, 'FR-GES', ['Grand Est'], 'GES', 'Grand Est'],
                [4004, 73, 'FR-HDF', ['Hauts-de-France'], 'HDF', 'Hauts-de-France'],
                [4005, 73, 'FR-IDF', ['Île-de-France'], 'IDF', 'Île-de-France'],
                [4006, 73, 'FR-NOR', ['Normandie'], 'NOR', 'Normandie'],
                [4007, 73, 'FR-NAQ', ['Nouvelle-Aquitaine'], 'NAQ', 'Nouvelle-Aquitaine'],
                [4008, 73, 'FR-OCC', ['Occitanie'], 'OCC', 'Occitanie'],
                [4009, 73, 'FR-PDL', ['Pays de la Loire'], 'PDL', 'Pays de la Loire'],
                [4010, 73, 'FR-PAC', ['Provence-Alpes-Côte d’Azur'], 'PAC', 'Provence-Alpes-Côte d’Azur'],
                [4011, 73, 'FR-GUA', ['Guadeloupe'], '971', 'Guadeloupe'],
                [4012, 73, 'FR-MTQ', ['Martinique'], '972', 'Martinique'],
                [4013, 73, 'FR-GUF', ['Guyane'], '973', 'Guyane'],
                [4014, 73, 'FR-REU', ['La Réunion'], '974', 'La Réunion'],
                [4015, 73, 'FR-MAY', ['Mayotte'], '976', 'Mayotte'],
                // India
                [1481, 99, 'DA', ['Dadra and Nagar Haveli'], 'DH', 'Dadra and Nagar Haveli and Daman and Diu'],
                [1498, 99, 'OR', ['Orissa'], 'OD', 'Odisha'],
                [1499, 99, 'PO', ['Pondicherry'], 'PY', 'Puducherry'],
                // Viet Nam, the 34 units of July 2025
                [3751, 230, 'AG', ['An Giang'], '44', 'An Giang'],
                [3755, 230, 'BC', ['Bac Ninh'], '56', 'Bắc Ninh'],
                [3762, 230, 'CM', ['Ca Mau'], '59', 'Cà Mau'],
                [3764, 230, 'CB', ['Cao Bang'], '04', 'Cao Bằng'],
                [3765, 230, 'DL', ['Dak Lak'], '33', 'Đắk Lắk'],
                [3768, 230, 'DB', ['Dien Bien'], '71', 'Điện Biên'],
                [3769, 230, 'DI', ['Dong Nai'], '39', 'Đồng Nai'],
                [3770, 230, 'DT', ['Dong Thap'], '45', 'Đồng Tháp'],
                [3771, 230, 'GL', ['Gia Lai'], '30', 'Gia Lai'],
                [3776, 230, 'HI', ['Ha Noi'], 'HN', 'Hà Nội'],
                [3778, 230, 'HH', ['Ha Tinh'], '23', 'Hà Tĩnh'],
                [3780, 230, 'HC', ['Ho Chi Minh City'], 'SG', 'Hồ Chí Minh City'],
                [3782, 230, 'HY', ['Hung Yen'], '66', 'Hưng Yên'],
                // Renamed or recoded regions in otherwise current lists
                [2487, 164, 'SB', ['San Blas'], 'KY', 'Guna Yala'],
                [871, 54, 'CH', ['Ciudad de La Habana'], '03', 'La Habana'],
                [2887, 185, 'DA', ['Dakar'], 'DK', 'Dakar'],
                [2888, 185, 'DI', ['Diourbel'], 'DB', 'Diourbel'],
                [2889, 185, 'FA', ['Fatick'], 'FK', 'Fatick'],
                [2890, 185, 'KA', ['Kaolack'], 'KL', 'Kaolack'],
                [2891, 185, 'KO', ['Kolda'], 'KD', 'Kolda'],
                [2892, 185, 'LO', ['Louga'], 'LG', 'Louga'],
                [2893, 185, 'MA', ['Matam'], 'MT', 'Matam'],
                [2895, 185, 'TA', ['Tambacounda'], 'TC', 'Tambacounda'],
                [2897, 185, 'ZI', ['Ziguinchor'], 'ZG', 'Ziguinchor'],
                [1985, 129, 'WP', ['Wilayah Persekutuan'], '14', 'Wilayah Persekutuan Kuala Lumpur'],
                // Finland, 19 regions
                [1085, 72, 'AL', ['Ahvenanmaan Laani'], '01', 'Ahvenanmaa'],
                [1089, 72, 'LA', ['Lapin Lanani'], '10', 'Lappi'],
                // Norway, the 15 counties of 2024
                [2440, 160, 'OL', ['Oslo'], '03', 'Oslo'],
                [2441, 160, 'RL', ['Rogaland'], '11', 'Rogaland'],
                [2435, 160, 'MR', ['More og Romdal'], '15', 'Møre og Romsdal'],
                [2437, 160, 'NL', ['Nordland'], '18', 'Nordland'],
                [2444, 160, 'SV', ['Svalbard'], '21', 'Svalbard'],
                [2438, 160, 'OF', ['Ostfold'], '31', 'Østfold'],
                [2429, 160, 'AK', ['Akershus'], '32', 'Akershus'],
                [2431, 160, 'BU', ['Buskerud'], '33', 'Buskerud'],
                [2448, 160, 'VF', ['Vestfold'], '39', 'Vestfold'],
                [2445, 160, 'TM', ['Telemark'], '40', 'Telemark'],
                [2446, 160, 'TR', ['Troms'], '55', 'Troms'],
                [2432, 160, 'FM', ['Finnmark'], '56', 'Finnmark'],
                // Kenya, 47 counties
                [1736, 110, 'NA', ['Nairobi Area'], '30', 'Nairobi City'],
                // Nepal, 7 provinces
                [2321, 149, 'KO', ['Kosi'], 'P1', 'Koshi'],
                [2315, 149, 'BA', ['Bagmati'], 'P3', 'Bagmati'],
                [2318, 149, 'GA', ['Gandaki'], 'P4', 'Gandaki'],
                [2322, 149, 'LU', ['Lumbini'], 'P5', 'Lumbini'],
                [2320, 149, 'KA', ['Karnali'], 'P6', 'Karnali'],
                // Rwanda, 5 provinces
                [2818, 177, 'KV', ['Kigali-ville'], '01', 'City of Kigali'],
                // Sudan, 18 states (the other ten are in South Sudan)
                [3035, 199, 'BAM', ['Al Bahr al Ahmar'], 'RS', 'Red Sea'],
                [3037, 199, 'JZR', ['Al Jazirah'], 'GZ', 'Gezira'],
                [3038, 199, 'KRT', ['Al Khartum'], 'KH', 'Khartoum'],
                [3039, 199, 'QDR', ['Al Qadarif'], 'GD', 'Gedaref'],
                [3041, 199, 'ANB', ['An Nil al Abyad'], 'NW', 'White Nile'],
                [3042, 199, 'ANZ', ['An Nil al Azraq'], 'NB', 'Blue Nile'],
                [3043, 199, 'ASH', ['Ash Shamaliyah'], 'NO', 'Northern'],
                [3047, 199, 'GDA', ['Gharb Darfur'], 'DW', 'West Darfur'],
                [3048, 199, 'GKU', ['Gharb Kurdufan'], 'GK', 'West Kordofan'],
                [3049, 199, 'JDA', ['Janub Darfur'], 'DS', 'South Darfur'],
                [3050, 199, 'JKU', ['Janub Kurdufan'], 'KS', 'South Kordofan'],
                [3052, 199, 'KSL', ['Kassala'], 'KA', 'Kassala'],
                [3053, 199, 'NNL', ['Nahr an Nil'], 'NR', 'River Nile'],
                [3055, 199, 'SDA', ['Shamal Darfur'], 'DN', 'North Darfur'],
                [3056, 199, 'SKU', ['Shamal Kurdufan'], 'KN', 'North Kordofan'],
                [3058, 199, 'SNR', ['Sinnar'], 'SI', 'Sennar'],
                // Latvia, 43 municipalities and cities
                [1846, 117, 'JGV', ['Jelgava'], 'JEL', 'Jelgava'],
                [1848, 117, 'LPK', ['Liepaja'], 'LPX', 'Liepāja'],
                [1849, 117, 'RZK', ['Rezekne'], 'REZ', 'Rēzekne'],
                [1850, 117, 'RGA', ['Riga'], 'RIX', 'Rīga'],
                [1851, 117, 'VSL', ['Ventspils'], 'VEN', 'Ventspils'],
                // Libya, 22 districts
                [1882, 121, 'NK', ['An Nuqat al Khams'], 'NQ', 'An Nuqat al Khams'],
                [1881, 121, 'KU', ['Al Kufrah'], 'KF', 'Al Kufrah'],
                [1883, 121, 'AS', ['Ash Shati\''], 'WS', 'Wadi ash Shati\''],
                [1887, 121, 'DA', ['Darnah'], 'DR', 'Darnah'],
                [1891, 121, 'MZ', ['Murzuq'], 'MQ', 'Murzuq'],
                [1894, 121, 'SU', ['Surt'], 'SR', 'Surt'],
                [1895, 121, 'TL', ['Tarabulus (Tripoli)'], 'TB', 'Tarabulus (Tripoli)'],
                // Albania, 12 counties
                [33, 2, 'BR', ['Berat'], '01', 'Berat'],
                [38, 2, 'DR', ['Durres'], '02', 'Durrës'],
                [39, 2, 'EL', ['Elbasan'], '03', 'Elbasan'],
                [41, 2, 'FR', ['Fier'], '04', 'Fier'],
                [42, 2, 'GJ', ['Gjirokaster'], '05', 'Gjirokastër'],
                [48, 2, 'KO', ['Korce'], '06', 'Korçë'],
                [50, 2, 'KU', ['Kukes'], '07', 'Kukës'],
                [52, 2, 'LE', ['Lezhe'], '08', 'Lezhë'],
                [37, 2, 'DI', ['Diber'], '09', 'Dibër'],
                [62, 2, 'SH', ['Shkoder'], '10', 'Shkodër'],
                [67, 2, 'TR', ['Tirane'], '11', 'Tiranë'],
                [68, 2, 'VL', ['Vlore'], '12', 'Vlorë'],
                // Côte d'Ivoire, 14 districts
                [790, 52, 'ABI', ['Abidjan'], 'AB', 'Abidjan'],
                [845, 52, 'YAM', ['Yamoussoukro'], 'YM', 'Yamoussoukro'],
                // Pakistan
                [2457, 162, 'B', ['Balochistan'], 'BA', 'Balochistan'],
                [2459, 162, 'I', ['Islamabad Capital Territory'], 'IS', 'Islamabad Capital Territory'],
                [2460, 162, 'N', ['North-West Frontier'], 'KP', 'Khyber Pakhtunkhwa'],
                [2461, 162, 'P', ['Punjab'], 'PB', 'Punjab'],
                [2462, 162, 'S', ['Sindh'], 'SD', 'Sindh'],
            ],
            'retire' => [
                // Slovenia
                [3981, 190, '190', ['Slovenia']],
                // Denmark (both are countries of their own)
                [908, 57, 'FO', ['Faroe Islands']],
                [909, 57, 'GL', ['Greenland']],
                // India
                [1482, 99, 'DM', ['Daman and Diu']],
                // Viet Nam, the 34 units of July 2025
                [3752, 230, 'BG', ['Bac Giang']],
                [3753, 230, 'BK', ['Bac Kan']],
                [3754, 230, 'BL', ['Bac Lieu']],
                [3756, 230, 'BR', ['Ba Ria-Vung Tau']],
                [3757, 230, 'BN', ['Ben Tre']],
                [3758, 230, 'BH', ['Binh Dinh']],
                [3759, 230, 'BU', ['Binh Duong']],
                [3760, 230, 'BP', ['Binh Phuoc']],
                [3761, 230, 'BT', ['Binh Thuan']],
                [3766, 230, 'DG', ['Dak Nong']],
                [3772, 230, 'HG', ['Ha Giang']],
                [3773, 230, 'HD', ['Hai Duong']],
                [3775, 230, 'HM', ['Ha Nam']],
                [3777, 230, 'HT', ['Ha Tay']],
                [3779, 230, 'HB', ['Hoa Binh']],
                [3781, 230, 'HU', ['Hau Giang']],
                // Indonesia
                [1511, 100, 'BD', ['BoDeTaBek']],
                // Cuba: duplicate of La Habana
                [876, 54, 'LH', ['La Habana']],
                // Finland, 19 regions
                [1086, 72, 'ES', ['Etela-Suomen Laani']],
                [1087, 72, 'IS', ['Ita-Suomen Laani']],
                [1088, 72, 'LS', ['Lansi-Suomen Laani']],
                [1090, 72, 'OU', ['Oulun Laani']],
                // Norway, the 15 counties of 2024
                [2430, 160, 'AA', ['Aust-Agder']],
                [2433, 160, 'HM', ['Hedmark']],
                [2434, 160, 'HL', ['Hordaland']],
                [2436, 160, 'NT', ['Nord-Trondelag']],
                [2439, 160, 'OP', ['Oppland']],
                [2442, 160, 'ST', ['Sor-Trondelag']],
                [2443, 160, 'SJ', ['Sogn og Fjordane']],
                [2447, 160, 'VA', ['Vest-Agder']],
                // Kenya, 47 counties
                [1733, 110, 'CE', ['Central']],
                [1734, 110, 'CO', ['Coast']],
                [1735, 110, 'EA', ['Eastern']],
                [1737, 110, 'NE', ['North Eastern']],
                [1738, 110, 'NY', ['Nyanza']],
                [1739, 110, 'RV', ['Rift Valley']],
                [1740, 110, 'WE', ['Western']],
                // Nepal, 7 provinces
                [2316, 149, 'BH', ['Bheri']],
                [2317, 149, 'DH', ['Dhawalagiri']],
                [2319, 149, 'JA', ['Janakpur']],
                [2323, 149, 'MA', ['Mahakali']],
                [2324, 149, 'ME', ['Mechi']],
                [2325, 149, 'NA', ['Narayani']],
                [2326, 149, 'RA', ['Rapti']],
                [2327, 149, 'SA', ['Sagarmatha']],
                [2328, 149, 'SE', ['Seti']],
                // Rwanda, 5 provinces
                [2809, 177, 'BU', ['Butare']],
                [2810, 177, 'BY', ['Byumba']],
                [2811, 177, 'CY', ['Cyangugu']],
                [2812, 177, 'GK', ['Gikongoro']],
                [2813, 177, 'GS', ['Gisenyi']],
                [2814, 177, 'GT', ['Gitarama']],
                [2815, 177, 'KG', ['Kibungo']],
                [2816, 177, 'KY', ['Kibuye']],
                [2817, 177, 'KR', ['Kigali Rurale']],
                [2819, 177, 'RU', ['Ruhengeri']],
                [2820, 177, 'UM', ['Umutara']],
                // Sudan, 18 states (the other ten are in South Sudan)
                [3034, 199, 'ANL', ['A\'ali an Nil']],
                [3036, 199, 'BRT', ['Al Buhayrat']],
                [3040, 199, 'WDH', ['Al Wahdah']],
                [3044, 199, 'BJA', ['Bahr al Jabal']],
                [3045, 199, 'GIS', ['Gharb al Istiwa\'iyah']],
                [3046, 199, 'GBG', ['Gharb Bahr al Ghazal']],
                [3051, 199, 'JQL', ['Junqali']],
                [3054, 199, 'SBG', ['Shamal Bahr al Ghazal']],
                [3057, 199, 'SIS', ['Sharq al Istiwa\'iyah']],
                [3059, 199, 'WRB', ['Warab']],
                // Latvia, 43 municipalities and cities
                [1819, 117, 'AIZ', ['Aizkraukles Rajons']],
                [1820, 117, 'ALU', ['Aluksnes Rajons']],
                [1821, 117, 'BAL', ['Balvu Rajons']],
                [1822, 117, 'BAU', ['Bauskas Rajons']],
                [1823, 117, 'CES', ['Cesu Rajons']],
                [1824, 117, 'DGR', ['Daugavpils Rajons']],
                [1825, 117, 'DOB', ['Dobeles Rajons']],
                [1826, 117, 'GUL', ['Gulbenes Rajons']],
                [1827, 117, 'JEK', ['Jekabpils Rajons']],
                [1828, 117, 'JGR', ['Jelgavas Rajons']],
                [1829, 117, 'KRA', ['Kraslavas Rajons']],
                [1830, 117, 'KUL', ['Kuldigas Rajons']],
                [1831, 117, 'LPR', ['Liepajas Rajons']],
                [1832, 117, 'LIM', ['Limbazu Rajons']],
                [1833, 117, 'LUD', ['Ludzas Rajons']],
                [1834, 117, 'MAD', ['Madonas Rajons']],
                [1835, 117, 'OGR', ['Ogres Rajons']],
                [1836, 117, 'PRE', ['Preilu Rajons']],
                [1837, 117, 'RZR', ['Rezeknes Rajons']],
                [1838, 117, 'RGR', ['Rigas Rajons']],
                [1839, 117, 'SAL', ['Saldus Rajons']],
                [1840, 117, 'TAL', ['Talsu Rajons']],
                [1841, 117, 'TUK', ['Tukuma Rajons']],
                [1842, 117, 'VLK', ['Valkas Rajons']],
                [1843, 117, 'VLM', ['Valmieras Rajons']],
                [1844, 117, 'VSR', ['Ventspils Rajons']],
                // Libya, 22 districts
                [1875, 121, 'AJ', ['Ajdabiya']],
                [1876, 121, 'AZ', ['Al \'Aziziyah']],
                [1877, 121, 'FA', ['Al Fatih']],
                [1880, 121, 'KH', ['Al Khums']],
                [1884, 121, 'AW', ['Awbari']],
                [1888, 121, 'GD', ['Ghadamis']],
                [1889, 121, 'GY', ['Gharyan']],
                [1893, 121, 'SW', ['Sawfajjin']],
                [1896, 121, 'TH', ['Tarhunah']],
                [1897, 121, 'TU', ['Tubruq']],
                [1898, 121, 'YA', ['Yafran']],
                [1899, 121, 'ZL', ['Zlitan']],
                // Albania, 12 counties
                [34, 2, 'BU', ['Bulqize']],
                [35, 2, 'DL', ['Delvine']],
                [36, 2, 'DV', ['Devoll']],
                [40, 2, 'ER', ['Kolonje']],
                [43, 2, 'GR', ['Gramsh']],
                [44, 2, 'HA', ['Has']],
                [45, 2, 'KA', ['Kavaje']],
                [46, 2, 'KB', ['Kurbin']],
                [47, 2, 'KC', ['Kucove']],
                [49, 2, 'KR', ['Kruje']],
                [51, 2, 'LB', ['Librazhd']],
                [53, 2, 'LU', ['Lushnje']],
                [54, 2, 'MM', ['Malesi e Madhe']],
                [55, 2, 'MK', ['Mallakaster']],
                [56, 2, 'MT', ['Mat']],
                [57, 2, 'MR', ['Mirdite']],
                [58, 2, 'PQ', ['Peqin']],
                [59, 2, 'PR', ['Permet']],
                [60, 2, 'PG', ['Pogradec']],
                [61, 2, 'PU', ['Puke']],
                [63, 2, 'SK', ['Skrapar']],
                [64, 2, 'SR', ['Sarande']],
                [65, 2, 'TE', ['Tepelene']],
                [66, 2, 'TP', ['Tropoje']],
                // Côte d'Ivoire, 14 districts
                [789, 52, 'ABE', ['Abengourou']],
                [791, 52, 'ABO', ['Aboisso']],
                [792, 52, 'ADI', ['Adiake']],
                [793, 52, 'ADZ', ['Adzope']],
                [794, 52, 'AGB', ['Agboville']],
                [795, 52, 'AGN', ['Agnibilekrou']],
                [796, 52, 'ALE', ['Alepe']],
                [797, 52, 'BOC', ['Bocanda']],
                [798, 52, 'BAN', ['Bangolo']],
                [799, 52, 'BEO', ['Beoumi']],
                [800, 52, 'BIA', ['Biankouma']],
                [801, 52, 'BDK', ['Bondoukou']],
                [802, 52, 'BGN', ['Bongouanou']],
                [803, 52, 'BFL', ['Bouafle']],
                [804, 52, 'BKE', ['Bouake']],
                [805, 52, 'BNA', ['Bouna']],
                [806, 52, 'BDL', ['Boundiali']],
                [807, 52, 'DKL', ['Dabakala']],
                [808, 52, 'DBU', ['Dabou']],
                [809, 52, 'DAL', ['Daloa']],
                [810, 52, 'DAN', ['Danane']],
                [811, 52, 'DAO', ['Daoukro']],
                [812, 52, 'DIM', ['Dimbokro']],
                [813, 52, 'DIV', ['Divo']],
                [814, 52, 'DUE', ['Duekoue']],
                [815, 52, 'FER', ['Ferkessedougou']],
                [816, 52, 'GAG', ['Gagnoa']],
                [817, 52, 'GBA', ['Grand-Bassam']],
                [818, 52, 'GLA', ['Grand-Lahou']],
                [819, 52, 'GUI', ['Guiglo']],
                [820, 52, 'ISS', ['Issia']],
                [821, 52, 'JAC', ['Jacqueville']],
                [822, 52, 'KAT', ['Katiola']],
                [823, 52, 'KOR', ['Korhogo']],
                [824, 52, 'LAK', ['Lakota']],
                [825, 52, 'MAN', ['Man']],
                [826, 52, 'MKN', ['Mankono']],
                [827, 52, 'MBA', ['Mbahiakro']],
                [828, 52, 'ODI', ['Odienne']],
                [829, 52, 'OUM', ['Oume']],
                [830, 52, 'SAK', ['Sakassou']],
                [831, 52, 'SPE', ['San-Pedro']],
                [832, 52, 'SAS', ['Sassandra']],
                [833, 52, 'SEG', ['Seguela']],
                [834, 52, 'SIN', ['Sinfra']],
                [835, 52, 'SOU', ['Soubre']],
                [836, 52, 'TAB', ['Tabou']],
                [837, 52, 'TAN', ['Tanda']],
                [838, 52, 'TIE', ['Tiebissou']],
                [839, 52, 'TIN', ['Tingrela']],
                [840, 52, 'TIA', ['Tiassale']],
                [841, 52, 'TBA', ['Touba']],
                [842, 52, 'TLP', ['Toulepleu']],
                [843, 52, 'TMD', ['Toumodi']],
                [844, 52, 'VAV', ['Vavoua']],
                [846, 52, 'ZUE', ['Zuenoula']],
                // Pakistan
                [2458, 162, 'T', ['Federally Administered Tribal Areas']],
            ],
            'add' => [
                // Bulgaria
                [4017, 33, '18', 'Ruse'],
                // India
                [4018, 99, 'CG', 'Chhattisgarh'],
                [4019, 99, 'JH', 'Jharkhand'],
                [4020, 99, 'LA', 'Ladakh'],
                [4021, 99, 'TS', 'Telangana'],
                [4022, 99, 'UK', 'Uttarakhand'],
                // Viet Nam, the 34 units of July 2025
                [4023, 230, '01', 'Lai Châu'],
                [4024, 230, '02', 'Lào Cai'],
                [4025, 230, '05', 'Sơn La'],
                [4026, 230, '07', 'Tuyên Quang'],
                [4027, 230, '09', 'Lạng Sơn'],
                [4028, 230, '13', 'Quảng Ninh'],
                [4029, 230, '18', 'Ninh Bình'],
                [4030, 230, '21', 'Thanh Hóa'],
                [4031, 230, '22', 'Nghệ An'],
                [4032, 230, '25', 'Quảng Trị'],
                [4033, 230, '26', 'Huế'],
                [4034, 230, '29', 'Quảng Ngãi'],
                [4035, 230, '34', 'Khánh Hòa'],
                [4036, 230, '35', 'Lâm Đồng'],
                [4037, 230, '37', 'Tây Ninh'],
                [4038, 230, '49', 'Vĩnh Long'],
                [4039, 230, '68', 'Phú Thọ'],
                [4040, 230, '69', 'Thái Nguyên'],
                // Indonesia
                [4041, 100, 'KR', 'Kepulauan Riau'],
                [4042, 100, 'KU', 'Kalimantan Utara'],
                [4043, 100, 'PB', 'Papua Barat'],
                [4044, 100, 'PD', 'Papua Barat Daya'],
                [4045, 100, 'PE', 'Papua Pegunungan'],
                [4046, 100, 'PS', 'Papua Selatan'],
                [4047, 100, 'PT', 'Papua Tengah'],
                [4048, 100, 'SR', 'Sulawesi Barat'],
                // Regions missing from otherwise current lists
                [4049, 43, 'AP', 'Arica y Parinacota'],
                [4050, 43, 'LR', 'Los Ríos'],
                [4051, 43, 'NB', 'Ñuble'],
                [4052, 62, 'SD', 'Santo Domingo de los Tsáchilas'],
                [4053, 62, 'SE', 'Santa Elena'],
                [4054, 167, 'LMA', 'Lima (Metropolitan Municipality)'],
                [4055, 164, '10', 'Panamá Oeste'],
                [4056, 164, 'EM', 'Emberá'],
                [4057, 164, 'NB', 'Ngäbe-Buglé'],
                [4058, 164, 'NT', 'Naso Tjër Di'],
                [4059, 54, '15', 'Artemisa'],
                [4060, 54, '16', 'Mayabeque'],
                [4061, 93, 'NI', 'Nippes'],
                [4062, 63, 'LX', 'Al Uqsur (Luxor)'],
                [4063, 185, 'KA', 'Kaffrine'],
                [4064, 185, 'KE', 'Kédougou'],
                [4065, 185, 'SE', 'Sédhiou'],
                [4066, 208, '27', 'Geita'],
                [4067, 208, '28', 'Katavi'],
                [4068, 208, '29', 'Njombe'],
                [4069, 208, '30', 'Simiyu'],
                [4070, 208, '31', 'Songwe'],
                [4071, 209, '38', 'Bueng Kan'],
                [4072, 113, '31', 'Ulsan-gwangyeoksi'],
                [4073, 113, '50', 'Sejong'],
                [4074, 129, '16', 'Wilayah Persekutuan Putrajaya'],
                [4075, 68, 'SI', 'Sidama'],
                [4076, 68, 'SW', 'Southwest Ethiopia Peoples'],
                [4077, 114, 'MU', 'Mubarak al Kabir'],
                [4078, 241, '22', 'Gusinje'],
                [4079, 241, '23', 'Petnjica'],
                [4080, 241, '24', 'Tuzi'],
                [4081, 241, '25', 'Zeta'],
                [4082, 238, '10', 'Muchinga'],
                // Finland, 19 regions
                [4083, 72, '02', 'Etelä-Karjala'],
                [4084, 72, '03', 'Etelä-Pohjanmaa'],
                [4085, 72, '04', 'Etelä-Savo'],
                [4086, 72, '05', 'Kainuu'],
                [4087, 72, '06', 'Kanta-Häme'],
                [4088, 72, '07', 'Keski-Pohjanmaa'],
                [4089, 72, '08', 'Keski-Suomi'],
                [4090, 72, '09', 'Kymenlaakso'],
                [4091, 72, '11', 'Pirkanmaa'],
                [4092, 72, '12', 'Pohjanmaa'],
                [4093, 72, '13', 'Pohjois-Karjala'],
                [4094, 72, '14', 'Pohjois-Pohjanmaa'],
                [4095, 72, '15', 'Pohjois-Savo'],
                [4096, 72, '16', 'Päijät-Häme'],
                [4097, 72, '17', 'Satakunta'],
                [4098, 72, '18', 'Uusimaa'],
                [4099, 72, '19', 'Varsinais-Suomi'],
                // Norway, the 15 counties of 2024
                [4100, 160, '34', 'Innlandet'],
                [4101, 160, '42', 'Agder'],
                [4102, 160, '46', 'Vestland'],
                [4103, 160, '50', 'Trøndelag'],
                // Kenya, 47 counties
                [4104, 110, '01', 'Baringo'],
                [4105, 110, '02', 'Bomet'],
                [4106, 110, '03', 'Bungoma'],
                [4107, 110, '04', 'Busia'],
                [4108, 110, '05', 'Elgeyo/Marakwet'],
                [4109, 110, '06', 'Embu'],
                [4110, 110, '07', 'Garissa'],
                [4111, 110, '08', 'Homa Bay'],
                [4112, 110, '09', 'Isiolo'],
                [4113, 110, '10', 'Kajiado'],
                [4114, 110, '11', 'Kakamega'],
                [4115, 110, '12', 'Kericho'],
                [4116, 110, '13', 'Kiambu'],
                [4117, 110, '14', 'Kilifi'],
                [4118, 110, '15', 'Kirinyaga'],
                [4119, 110, '16', 'Kisii'],
                [4120, 110, '17', 'Kisumu'],
                [4121, 110, '18', 'Kitui'],
                [4122, 110, '19', 'Kwale'],
                [4123, 110, '20', 'Laikipia'],
                [4124, 110, '21', 'Lamu'],
                [4125, 110, '22', 'Machakos'],
                [4126, 110, '23', 'Makueni'],
                [4127, 110, '24', 'Mandera'],
                [4128, 110, '25', 'Marsabit'],
                [4129, 110, '26', 'Meru'],
                [4130, 110, '27', 'Migori'],
                [4131, 110, '28', 'Mombasa'],
                [4132, 110, '29', 'Murang\'a'],
                [4133, 110, '31', 'Nakuru'],
                [4134, 110, '32', 'Nandi'],
                [4135, 110, '33', 'Narok'],
                [4136, 110, '34', 'Nyamira'],
                [4137, 110, '35', 'Nyandarua'],
                [4138, 110, '36', 'Nyeri'],
                [4139, 110, '37', 'Samburu'],
                [4140, 110, '38', 'Siaya'],
                [4141, 110, '39', 'Taita/Taveta'],
                [4142, 110, '40', 'Tana River'],
                [4143, 110, '41', 'Tharaka-Nithi'],
                [4144, 110, '42', 'Trans Nzoia'],
                [4145, 110, '43', 'Turkana'],
                [4146, 110, '44', 'Uasin Gishu'],
                [4147, 110, '45', 'Vihiga'],
                [4148, 110, '46', 'Wajir'],
                [4149, 110, '47', 'West Pokot'],
                // Nepal, 7 provinces
                [4150, 149, 'P2', 'Madhesh'],
                [4151, 149, 'P7', 'Sudurpashchim'],
                // Rwanda, 5 provinces
                [4152, 177, '02', 'Eastern'],
                [4153, 177, '03', 'Northern'],
                [4154, 177, '04', 'Western'],
                [4155, 177, '05', 'Southern'],
                // Sudan, 18 states (the other ten are in South Sudan)
                [4156, 199, 'DC', 'Central Darfur'],
                [4157, 199, 'DE', 'East Darfur'],
                // Latvia, 43 municipalities and cities
                [4158, 117, '002', 'Aizkraukles novads'],
                [4159, 117, '007', 'Alūksnes novads'],
                [4160, 117, '011', 'Ādažu novads'],
                [4161, 117, '015', 'Balvu novads'],
                [4162, 117, '016', 'Bauskas novads'],
                [4163, 117, '022', 'Cēsu novads'],
                [4164, 117, '026', 'Dobeles novads'],
                [4165, 117, '033', 'Gulbenes novads'],
                [4166, 117, '041', 'Jelgavas novads'],
                [4167, 117, '042', 'Jēkabpils novads'],
                [4168, 117, '047', 'Krāslavas novads'],
                [4169, 117, '050', 'Kuldīgas novads'],
                [4170, 117, '052', 'Ķekavas novads'],
                [4171, 117, '054', 'Limbažu novads'],
                [4172, 117, '056', 'Līvānu novads'],
                [4173, 117, '058', 'Ludzas novads'],
                [4174, 117, '059', 'Madonas novads'],
                [4175, 117, '062', 'Mārupes novads'],
                [4176, 117, '067', 'Ogres novads'],
                [4177, 117, '068', 'Olaines novads'],
                [4178, 117, '073', 'Preiļu novads'],
                [4179, 117, '077', 'Rēzeknes novads'],
                [4180, 117, '080', 'Ropažu novads'],
                [4181, 117, '087', 'Salaspils novads'],
                [4182, 117, '088', 'Saldus novads'],
                [4183, 117, '089', 'Saulkrastu novads'],
                [4184, 117, '091', 'Siguldas novads'],
                [4185, 117, '094', 'Smiltenes novads'],
                [4186, 117, '097', 'Talsu novads'],
                [4187, 117, '099', 'Tukuma novads'],
                [4188, 117, '101', 'Valkas novads'],
                [4189, 117, '102', 'Varakļānu novads'],
                [4190, 117, '106', 'Ventspils novads'],
                [4191, 117, '111', 'Augšdaugavas novads'],
                [4192, 117, '112', 'Dienvidkurzemes novads'],
                [4193, 117, '113', 'Valmieras novads'],
                // Libya, 22 districts
                [4194, 121, 'BU', 'Al Butnan'],
                [4195, 121, 'GT', 'Ghat'],
                [4196, 121, 'JG', 'Al Jabal al Gharbi'],
                [4197, 121, 'JI', 'Al Jafarah'],
                [4198, 121, 'MB', 'Al Marqab'],
                [4199, 121, 'MJ', 'Al Marj'],
                [4200, 121, 'NL', 'Nalut'],
                [4201, 121, 'WA', 'Al Wahat'],
                [4202, 121, 'WD', 'Wadi al Hayat'],
                // Côte d'Ivoire, 14 districts
                [4203, 52, 'BS', 'Bas-Sassandra'],
                [4204, 52, 'CM', 'Comoé'],
                [4205, 52, 'DN', 'Denguélé'],
                [4206, 52, 'GD', 'Gôh-Djiboua'],
                [4207, 52, 'LC', 'Lacs'],
                [4208, 52, 'LG', 'Lagunes'],
                [4209, 52, 'MG', 'Montagnes'],
                [4210, 52, 'SM', 'Sassandra-Marahoué'],
                [4211, 52, 'SV', 'Savanes'],
                [4212, 52, 'VB', 'Vallée du Bandama'],
                [4213, 52, 'WR', 'Woroba'],
                [4214, 52, 'ZZ', 'Zanzan'],
                // Pakistan
                [4215, 162, 'GB', 'Gilgit-Baltistan'],
                [4216, 162, 'JK', 'Azad Jammu and Kashmir'],
                // Hungary
                [4217, 97, 'ED', 'Érd'],
                [4218, 97, 'ST', 'Salgótarján'],
                [4219, 97, 'SK', 'Szekszárd'],
                [4220, 97, 'VM', 'Veszprém (City)'],
            ],
        ],
    ];

    //   change: [country id, alpha-2, alpha-3, names shipped for the row, corrected alpha-2, corrected alpha-3, corrected name]
    //   retire: [country id, alpha-2, alpha-3, names shipped for the row] — disabled, never deleted
    //   add:    [seed id, alpha-2, alpha-3, numeric code, name]
    private const COUNTRY_CORRECTIONS = [
        '6.7.2' => [
            'change' => [
                [27, 'BA', 'BIH', ['Bosnia and Herzegowina'], 'BA', 'BIH', 'Bosnia and Herzegovina'],
                [39, 'CV', 'CPV', ['Cape Verde'], 'CV', 'CPV', 'Cabo Verde'],
                [52, 'CI', 'CIV', ['Cote D\'Ivoire'], 'CI', 'CIV', 'Côte d\'Ivoire'],
                [56, 'CZ', 'CZE', ['Czech Republic'], 'CZ', 'CZE', 'Czechia'],
                [91, 'GW', 'GNB', ['Guinea-bissau'], 'GW', 'GNB', 'Guinea-Bissau'],
                [94, 'HM', 'HMD', ['Heard and Mc Donald Islands'], 'HM', 'HMD', 'Heard Island and McDonald Islands'],
                [121, 'LY', 'LBY', ['Libyan Arab Jamahiriya'], 'LY', 'LBY', 'Libya'],
                [125, 'MO', 'MAC', ['Macau'], 'MO', 'MAC', 'Macao'],
                [126, 'MK', 'MKD', ['Macedonia, The Former Yugoslav Republic of'], 'MK', 'MKD', 'North Macedonia'],
                [174, 'RE', 'REU', ['Reunion'], 'RE', 'REU', 'Réunion'],
                [189, 'SK', 'SVK', ['Slovakia (Slovak Republic)'], 'SK', 'SVK', 'Slovakia'],
                [197, 'SH', 'SHN', ['St. Helena'], 'SH', 'SHN', 'Saint Helena, Ascension and Tristan da Cunha'],
                [198, 'PM', 'SPM', ['St. Pierre and Miquelon'], 'PM', 'SPM', 'Saint Pierre and Miquelon'],
                [201, 'SJ', 'SJM', ['Svalbard and Jan Mayen Islands'], 'SJ', 'SJM', 'Svalbard and Jan Mayen'],
                [202, 'SZ', 'SWZ', ['Swaziland'], 'SZ', 'SWZ', 'Eswatini'],
                [215, 'TR', 'TUR', ['Turkey'], 'TR', 'TUR', 'Türkiye'],
                [233, 'WF', 'WLF', ['Wallis and Futuna Islands'], 'WF', 'WLF', 'Wallis and Futuna'],
                [175, 'RO', 'ROM', ['Romania'], 'RO', 'ROU', 'Romania'],
                [237, 'ZR', 'ZAR', ['Zaire'], 'CD', 'COD', 'Congo, Democratic Republic of the'],
            ],
            'retire' => [
                [74, 'FX', 'FXX', ['France, Metropolitan']],
                [151, 'AN', 'ANT', ['Netherlands Antilles']],
            ],
            'add' => [
                [242, 'AX', 'ALA', 248, 'Åland Islands'],
                [243, 'BQ', 'BES', 535, 'Bonaire, Sint Eustatius and Saba'],
                [244, 'CW', 'CUW', 531, 'Curaçao'],
                [245, 'GG', 'GGY', 831, 'Guernsey'],
                [246, 'IM', 'IMN', 833, 'Isle of Man'],
                [247, 'JE', 'JEY', 832, 'Jersey'],
                [248, 'BL', 'BLM', 652, 'Saint Barthélemy'],
                [249, 'MF', 'MAF', 663, 'Saint Martin (French part)'],
                [250, 'SX', 'SXM', 534, 'Sint Maarten (Dutch part)'],
                [251, 'SS', 'SSD', 728, 'South Sudan'],
                [252, 'PS', 'PSE', 275, 'Palestine, State of'],
            ],
        ],
    ];

    /** @return array{renamed: int, recoded: int, retired: int, added: int, kept: int, in_use: int} — an empty $previousVersion applies every release's entries. */
    public static function apply(DatabaseInterface $db, string $previousVersion): array
    {
        return self::inTransaction($db, static fn (): array => self::applyZoneCorrections($db, $previousVersion));
    }

    /** @return array{changed: int, retired: int, added: int, kept: int, in_use: int} */
    public static function applyCountries(DatabaseInterface $db, string $previousVersion): array
    {
        return self::inTransaction($db, static fn (): array => self::applyCountryCorrections($db, $previousVersion));
    }

    private static function inTransaction(DatabaseInterface $db, callable $work): array
    {
        $db->transactionStart();

        try {
            $result = $work();
            $db->transactionCommit();
        } catch (\Throwable $e) {
            $db->transactionRollback();

            throw $e;
        }

        return $result;
    }

    private static function applyZoneCorrections(DatabaseInterface $db, string $previousVersion): array
    {
        $result = ['renamed' => 0, 'recoded' => 0, 'retired' => 0, 'added' => 0, 'kept' => 0, 'in_use' => 0];

        foreach (self::pending(self::CORRECTIONS, $previousVersion) as $entries) {
            $rows  = self::loadZones($db, $entries);
            $inUse = self::idsInUse($db, 'zone_id');

            // A geozone that names zones one by one cannot match a zone added later, so tax and shipping would
            // miss it: such a country keeps its zone list, and new zones wait switched off for the owner.
            $zoned = self::countriesWithZoneRules($db);

            // Read before anything is disabled.
            $showing = self::countriesShowingZones($db);

            foreach (array_intersect(array_keys($zoned), array_column([...$entries['retire'], ...$entries['add']], 1)) as $countryId) {
                self::log(\sprintf('Country %d has geozone rules for single zones: its outdated zones stay enabled and new zones are added switched off.', $countryId));
            }

            $changes = array_merge(
                array_map(static fn (array $e): array => [$e[0], $e[1], $e[2], $e[3], $e[2], $e[4]], $entries['rename']),
                $entries['recode']
            );

            foreach ($changes as [$id, $countryId, $code, $shipped, $newCode, $name]) {
                $row = $rows[$id] ?? null;

                if ($row === null || ($row->zone_code === $newCode && $row->zone_name === $name)) {
                    continue;
                }

                if (!self::isShipped($row, $id, $countryId, $code, $shipped)) {
                    $result['kept']++;
                    continue;
                }

                if ($newCode !== $code && self::zoneCodeTaken($db, $countryId, $newCode, $id)) {
                    self::log(\sprintf('Zone %d (%s, "%s") keeps its code: another zone of the country already uses "%s".', $id, $code, $row->zone_name, $newCode));
                    $result['kept']++;
                    continue;
                }

                self::updateZone($db, $id, $newCode, $name);
                $result[$newCode === $code ? 'renamed' : 'recoded']++;
            }

            foreach ($entries['retire'] as [$id, $countryId, $code, $shipped]) {
                $row = $rows[$id] ?? null;

                if ($row === null || (int) $row->enabled === 0) {
                    continue;
                }

                if (!self::isShipped($row, $id, $countryId, $code, $shipped)) {
                    $result['kept']++;
                } elseif (isset($zoned[$countryId])) {
                    $result['in_use']++;
                } elseif (isset($inUse[$id])) {
                    self::log(\sprintf('Zone %d (%s, "%s") is out of date but stays enabled: the store address uses it.', $id, $code, $row->zone_name));
                    $result['in_use']++;
                } else {
                    self::disable($db, '#__j2commerce_zones', 'j2commerce_zone_id', $id);
                    $result['retired']++;
                }
            }

            foreach ($entries['add'] as [$id, $countryId, $code, $name]) {
                $result['added'] += self::addZone($db, $id, $countryId, $code, $name, isset($showing[$countryId]) && !isset($zoned[$countryId]));
            }
        }

        return $result;
    }

    private static function applyCountryCorrections(DatabaseInterface $db, string $previousVersion): array
    {
        $result = ['changed' => 0, 'retired' => 0, 'added' => 0, 'kept' => 0, 'in_use' => 0];

        foreach (self::pending(self::COUNTRY_CORRECTIONS, $previousVersion) as $entries) {
            $rows  = self::loadCountries($db);
            $codes = array_map(static fn (object $row): string => strtoupper((string) $row->country_isocode_2), $rows);
            $inUse = self::idsInUse($db, 'country_id');

            // A store that switched off most countries sells to a chosen few; new ones start switched off there.
            $sellsWidely = 2 * \count(array_filter($rows, static fn (object $row): bool => (int) $row->enabled === 1)) >= \count($rows);

            // Every geozone rule names its country, so no tax or shipping rule covers a country added later.
            $hasRules = self::hasGeozoneRules($db);
            $added    = $result['added'];

            foreach ($entries['change'] as [$id, $iso2, $iso3, $shipped, $newIso2, $newIso3, $name]) {
                $row = $rows[$id] ?? null;

                if ($row === null || ($row->country_isocode_2 === $newIso2 && $row->country_isocode_3 === $newIso3 && $row->country_name === $name)) {
                    continue;
                }

                if (!self::isShippedCountry($row, $id, $iso2, $iso3, $shipped)) {
                    $result['kept']++;
                    continue;
                }

                if ($newIso2 !== $iso2 && \in_array($newIso2, $codes, true)) {
                    self::log(\sprintf('Country %d (%s, "%s") was not changed: the store already has a country with the code %s.', $id, $iso2, $row->country_name, $newIso2));
                    $result['kept']++;
                    continue;
                }

                self::updateCountry($db, $id, $newIso2, $newIso3, $name);
                $codes[$id] = $newIso2;
                $result['changed']++;
            }

            foreach ($entries['retire'] as [$id, $iso2, $iso3, $shipped]) {
                $row = $rows[$id] ?? null;

                if ($row === null || (int) $row->enabled === 0) {
                    continue;
                }

                if (!self::isShippedCountry($row, $id, $iso2, $iso3, $shipped)) {
                    $result['kept']++;
                } elseif (isset($inUse[$id])) {
                    self::log(\sprintf('Country %d (%s, "%s") is withdrawn but stays enabled: a geozone or the store address uses it.', $id, $iso2, $row->country_name));
                    $result['in_use']++;
                } else {
                    self::disable($db, '#__j2commerce_countries', 'j2commerce_country_id', $id);
                    $result['retired']++;
                }
            }

            foreach ($entries['add'] as [$id, $iso2, $iso3, $number, $name]) {
                if (\in_array($iso2, $codes, true)) {
                    continue;
                }

                $row = (object) [
                    'country_name'        => $name,
                    'country_isocode_2'   => $iso2,
                    'country_isocode_3'   => $iso3,
                    'country_isocode_num' => $number,
                    'enabled'             => $sellsWidely && !$hasRules ? 1 : 0,
                    'ordering'            => 0,
                ];

                if (!isset($rows[$id])) {
                    $row->j2commerce_country_id = $id;
                }

                $db->insertObject('#__j2commerce_countries', $row, 'j2commerce_country_id');

                // Auto-increment may have picked the seed id of a later entry.
                $rows[(int) $row->j2commerce_country_id] = $row;
                $result['added']++;
            }

            if ($hasRules && $result['added'] > $added) {
                self::log('The store has geozone rules, and none covers a new country: the new countries are added switched off.');
            }
        }

        return $result;
    }

    private static function pending(array $corrections, string $previousVersion): array
    {
        return array_filter(
            $corrections,
            static fn (string $since): bool => $previousVersion === '' || version_compare($previousVersion, $since, '<'),
            \ARRAY_FILTER_USE_KEY
        );
    }

    /** @return array<int, object> */
    private static function loadZones(DatabaseInterface $db, array $entries): array
    {
        $ids = array_merge(array_column($entries['rename'], 0), array_column($entries['recode'], 0), array_column($entries['retire'], 0));

        if ($ids === []) {
            return [];
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_zone_id', 'country_id', 'zone_code', 'zone_name', 'enabled']))
            ->from($db->quoteName('#__j2commerce_zones'))
            ->whereIn($db->quoteName('j2commerce_zone_id'), $ids);

        return $db->setQuery($query)->loadObjectList('j2commerce_zone_id') ?: [];
    }

    /** @return array<int, object> */
    private static function loadCountries(DatabaseInterface $db): array
    {
        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_country_id', 'country_name', 'country_isocode_2', 'country_isocode_3', 'enabled']))
            ->from($db->quoteName('#__j2commerce_countries'));

        return $db->setQuery($query)->loadObjectList('j2commerce_country_id') ?: [];
    }

    /**
     * Ids a geozone rule or the store address holds; tax and shipping rules reach a region through a geozone only.
     *
     * @param   'zone_id'|'country_id'  $column
     *
     * @return  array<int, true>
     */
    private static function idsInUse(DatabaseInterface $db, string $column): array
    {
        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName($column))
            ->from($db->quoteName('#__j2commerce_geozonerules'));

        $ids   = array_map('intval', $db->setQuery($query)->loadColumn() ?: []);
        $ids[] = (int) ComponentHelper::getParams('com_j2commerce')->get($column, 0);

        return array_fill_keys(array_filter($ids), true);
    }

    private static function hasGeozoneRules(DatabaseInterface $db): bool
    {
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_geozonerules'))
            ->where($db->quoteName('country_id') . ' > 0');

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    /** @return array<int, true> */
    private static function countriesWithZoneRules(DatabaseInterface $db): array
    {
        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('country_id'))
            ->from($db->quoteName('#__j2commerce_geozonerules'))
            ->where($db->quoteName('zone_id') . ' > 0');

        return array_fill_keys(array_map('intval', $db->setQuery($query)->loadColumn() ?: []), true);
    }

    /**
     * Countries whose zones are mostly switched on; a store that offers only a few zones of a country chose them.
     *
     * @return  array<int, true>
     */
    private static function countriesShowingZones(DatabaseInterface $db): array
    {
        $query = $db->getQuery(true)
            ->select($db->quoteName('country_id'))
            ->from($db->quoteName('#__j2commerce_zones'))
            ->group($db->quoteName('country_id'))
            ->having('2 * SUM(' . $db->quoteName('enabled') . ' = 1) >= COUNT(*)');

        return array_fill_keys(array_map('intval', $db->setQuery($query)->loadColumn() ?: []), true);
    }

    private static function log(string $message): void
    {
        Log::add($message, Log::INFO, 'com_j2commerce');
    }

    /** @param list<string> $shipped */
    private static function isShipped(object $row, int $id, int $countryId, string $code, array $shipped): bool
    {
        // Compared in PHP: the column collation would treat a case or accent edit as unchanged.
        if ((int) $row->country_id === $countryId && $row->zone_code === $code && \in_array($row->zone_name, $shipped, true)) {
            return true;
        }

        self::log(\sprintf('Zone %d (%s, "%s") no longer matches the shipped row; its correction was not applied.', $id, $row->zone_code, $row->zone_name));

        return false;
    }

    /** @param list<string> $shipped */
    private static function isShippedCountry(object $row, int $id, string $iso2, string $iso3, array $shipped): bool
    {
        if ($row->country_isocode_2 === $iso2 && $row->country_isocode_3 === $iso3 && \in_array($row->country_name, $shipped, true)) {
            return true;
        }

        self::log(\sprintf('Country %d (%s, "%s") no longer matches the shipped row; its correction was not applied.', $id, $row->country_isocode_2, $row->country_name));

        return false;
    }

    private static function zoneCodeTaken(DatabaseInterface $db, int $countryId, string $code, int $exceptId): bool
    {
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_zones'))
            ->where($db->quoteName('country_id') . ' = :country')
            ->where($db->quoteName('zone_code') . ' = :code')
            ->where($db->quoteName('j2commerce_zone_id') . ' <> :id')
            ->bind(':country', $countryId, ParameterType::INTEGER)
            ->bind(':code', $code)
            ->bind(':id', $exceptId, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    private static function updateZone(DatabaseInterface $db, int $id, string $code, string $name): void
    {
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_zones'))
            ->set($db->quoteName('zone_code') . ' = :code')
            ->set($db->quoteName('zone_name') . ' = :name')
            ->where($db->quoteName('j2commerce_zone_id') . ' = :id')
            ->bind(':code', $code)
            ->bind(':name', $name)
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    private static function updateCountry(DatabaseInterface $db, int $id, string $iso2, string $iso3, string $name): void
    {
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_countries'))
            ->set($db->quoteName('country_isocode_2') . ' = :iso2')
            ->set($db->quoteName('country_isocode_3') . ' = :iso3')
            ->set($db->quoteName('country_name') . ' = :name')
            ->where($db->quoteName('j2commerce_country_id') . ' = :id')
            ->bind(':iso2', $iso2)
            ->bind(':iso3', $iso3)
            ->bind(':name', $name)
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    private static function disable(DatabaseInterface $db, string $table, string $key, int $id): void
    {
        $query = $db->getQuery(true)
            ->update($db->quoteName($table))
            ->set($db->quoteName('enabled') . ' = 0')
            ->where($db->quoteName($key) . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    private static function addZone(DatabaseInterface $db, int $id, int $countryId, string $code, string $name, bool $enabled): int
    {
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_zones'))
            ->where($db->quoteName('country_id') . ' = :country')
            ->extendWhere('AND', [
                $db->quoteName('zone_code') . ' = :code',
                $db->quoteName('zone_name') . ' = :name',
            ], 'OR')
            ->bind(':country', $countryId, ParameterType::INTEGER)
            ->bind(':code', $code)
            ->bind(':name', $name);

        if ((int) $db->setQuery($query)->loadResult() > 0) {
            return 0;
        }

        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_zone_id'))
            ->from($db->quoteName('#__j2commerce_zones'))
            ->where($db->quoteName('j2commerce_zone_id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $row = (object) [
            'country_id' => $countryId,
            'zone_code'  => $code,
            'zone_name'  => $name,
            'enabled'    => $enabled ? 1 : 0,
            'ordering'   => 0,
        ];

        // Keep the seed's id where it is free so the row matches a fresh install; otherwise let
        // auto-increment pick one rather than skip the zone.
        if ($db->setQuery($query)->loadResult() === null) {
            $row->j2commerce_zone_id = $id;
        }

        $db->insertObject('#__j2commerce_zones', $row);

        return 1;
    }
}
