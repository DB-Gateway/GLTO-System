# Branch and area mapping

Updated on 2026-11-04 from `Active_Business_Units_110426.xlsx`. The active dealership roster contains 95 branches with their exact Detail Description as branch name, assigned strictly to the 10 available system LTO service areas (`NCR`, `SOUTH LUZON`, `NORTH LUZON`, `PALAWAN`, `NEGROS`, `ISABELA`, `CAGAYAN DE ORO`, `DAVAO`, `CEBU`, `CAMARINES SUR`).

## Assignment decisions

- Honda Marcos Highway is in Pasig City: NCR. Honda Cainta is in Rizal: SOUTH LUZON.
- Mitsubishi Sucat is in Paranaque City: NCR, despite some dealer marketing referring to South Luzon.
- Bacoor, Carmona, Dasmarinas, Lipa, and Cainta are in CALABARZON: SOUTH LUZON.
- Mitsubishi Valencia is in Bukidnon: CAGAYAN DE ORO (Northern Mindanao service cluster).
- MG Bohol uses CEBU and MG Butuan uses CAGAYAN DE ORO.
- GEELY Talisay Cebu uses CEBU.
- OMODA & JAECOO (OJ) branches are mapped to their respective operational regions (Abad Santos, Greenhills, Pasong Tamo, Makati -> NCR; Bacoor, Carmona, Lipa -> SOUTH LUZON; Butuan, CDO, Kauswagan Sales -> CAGAYAN DE ORO; Matina -> DAVAO; V. Rama, Talisay Cebu -> CEBU).
- FUSO Lipa is in Batangas: SOUTH LUZON.
- Geely Naga, Mitsubishi CamSur (Pili), and Mitsubishi Legazpi (Albay, Bicol Region V) are in CAMARINES SUR.
- Honda Cauayan is in ISABELA (routed under CNC - Luzon).
- Suzuki Palawan is in PALAWAN (routed under CNC - Luzon).

## CNC & LTO Routing

- **CNC - Luzon (6 areas, 53 dealers)**: `NCR` (26), `SOUTH LUZON` (16), `NORTH LUZON` (6), `CAMARINES SUR` (3), `ISABELA` (1), `PALAWAN` (1)
- **CNC - VisMin (4 areas, 42 dealers)**: `CEBU` (21), `DAVAO` (9), `CAGAYAN DE ORO` (8), `NEGROS` (4)
- Each dealer's designated LTO office is `LTO {AREA} Department` (`LTO Supervisor` + `LTO Staff` assigned to the dealer's area).
- Every branch's isolated account circle consists of its branch-specific `Dealers` and `GM` accounts (95 each), linked to that branch's designated `LTO {AREA} Department` and `CNC` group (`Luzon` or `VisMin`). `Central Admin` is a single view-only account (`centraladmin`) with access across all branches.

## Counts

| Area | CNC Group | Branches |
| --- | --- | ---: |
| NCR | Luzon | 26 |
| CEBU | VisMin | 21 |
| SOUTH LUZON | Luzon | 16 |
| DAVAO | VisMin | 9 |
| CAGAYAN DE ORO | VisMin | 8 |
| NORTH LUZON | Luzon | 6 |
| NEGROS | VisMin | 4 |
| CAMARINES SUR | Luzon | 3 |
| ISABELA | Luzon | 1 |
| PALAWAN | Luzon | 1 |
| **Total** | | **95** |

## NCR (26)

- Mitsubishi Sucat
- Mitsubishi Quezon Ave.
- Mitsubishi Fairview
- Mitsubishi Pasig
- Mitsubishi Greenhills
- GEELY Mandaluyong
- OJ Abad Santos
- OJ Greenhills
- OJ Pasong Tamo
- OJ Makati
- Hyundai Makati
- MG Las Pinas
- Vinfast Otis
- Suzuki Makati
- Kia Otis
- Honda Fairview
- Honda Marcos Highway
- Honda Alabang
- Honda Makati
- Honda Manila Bay
- Jetour GAIA - BGC
- Jetour Manila Bay
- Baic Manila Bay
- Baic BGC
- Lynk & Co Makati
- ICAUR Makati

## SOUTH LUZON (16)

- FUSO Lipa
- GEELY Cainta
- GEELY Dasmarinas
- GEELY Lipa
- OJ Bacoor
- OJ Carmona
- OJ Lipa
- Kia San Pablo
- MG San Pablo
- Suzuki San Pablo
- Suzuki Sta. Rosa
- Changan Bacoor
- Changan Batangas
- Kia Dasmarinas
- MG Batangas
- Honda Cainta

## NORTH LUZON (6)

- GEELY Pampanga
- GEELY Tarlac
- GEELY Baliwag
- MG Marilao
- Changan Angeles
- MG Angeles

## PALAWAN (1)

- Suzuki Palawan

## NEGROS (4)

- Mitsubishi Talisay Negros
- MG Dumaguete
- Vinfast Bacolod
- Honda Bacolod

## ISABELA (1)

- Honda Cauayan

## CAGAYAN DE ORO (8)

- Mitsubishi Valencia
- MG Butuan
- OJ Butuan
- OJ CDO
- OJ Kauswagan Sales
- Vinfast CDO
- Kia CDO
- Honda Cagayan

## DAVAO (9)

- Mitsubishi Matina Davao
- Mitsubishi Buhangin Davao
- GEELY Lanang
- GEELY Tagum
- OJ Matina
- Hyundai Matina
- Kia Matina
- Lynk & Co Davao
- ICAUR Davao

## CEBU (21)

- Mitsubishi Talisay Cebu
- Mitsubishi Gorordo Cebu
- MG Gorordo Cebu
- MG Bohol
- MG Cebu South
- GEELY Gorordo
- GEELY Mandaue
- GEELY Talisay Cebu
- OJ V. Rama
- OJ Talisay Cebu
- Hyundai Mandaue Cebu
- Vinfast V. Rama
- Kia Mandaue
- Kia Talisay
- Mercedes Benz Cebu
- Honda Talisay
- Honda Cebu City
- Jetour Cebu
- Lynk & Co Cebu
- ICAUR Cebu
- Xpeng Cebu

## CAMARINES SUR (3)

- Geely Naga
- Mitsubishi CamSur
- Mitsubishi Legazpi

## Location sources

- [Honda Marcos Highway official opening announcement](https://www.hondaphil.com/en/posts/honda-welcomes-its-38th-dealership-in-marcos-highway): Barangay Dela Paz, Pasig City.
- [Honda Fairview and Cainta official announcement](https://www.hondaphil.com/news/honda-cars-philippines-strengthens-its-dealer-network-with-the-inauguration-of-honda-cars-fairview-and-honda-cars-cainta): Quezon City and Cainta, Rizal.
- [Mitsubishi Sucat official announcement](https://www.mitsubishi-motors.com.ph/articles/mmpc-expands-dealer-network-in-sucat-paranaque): Paranaque City.
- [Mitsubishi Talisay Negros official announcement](https://www.mitsubishi-motors.com.ph/articles/mmpc-welcomes-gateway-south-talisay-negros): Talisay City, Negros Occidental.
- [MG official dealer locator](https://mgmotor.com.ph/find-a-dealer/): Bohol/Tagbilaran, Butuan/Agusan del Norte, Dumaguete/Sibulan/Negros Oriental, and Cebu/Gorordo. Dealer addresses are embedded in the public page data.
- [VinFast official dealer locator](https://vinfastauto.ph/en/dealer-locator): Bacolod, Negros Occidental.
- [XPENG official Philippines locator](https://www.xpeng.com/ph/find-us): Cebu Gateway is in Mandaue City, Cebu.
- [BDO participating Mitsubishi dealers](https://www.bdo.com.ph/personal/loans/auto-loan/deals-on-wheels/details-page.3014): Valencia/Bukidnon, Gorordo/Cebu and Matina/Davao.
- [Suzuki Santa Rosa official announcement](https://auto.suzuki.com.ph/pages/santa-rosa-soft-opening): Santa Rosa, Laguna.
- [BGC official FAQ](https://bgc.com.ph/faqs/): Taguig City, Metro Manila.
- [Baliwag city government](https://baliwag.gov.ph/): Bulacan. The Geely branch assignment follows the location in the supplied branch name.
