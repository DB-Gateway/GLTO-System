<?php

namespace App\Support;

/** The supplied dealership roster, assigned to the system's LTO service areas. */
class VehicleBranches
{
    public const BRANDS = [
        'MITSUBISHI', 'HONDA', 'KIA', 'SUZUKI', 'HYUNDAI',
        'GEELY', 'OMODA & JAECOO', 'MG', 'CHANGAN', 'JETOUR', 'BAIC',
    ];

    // Location research and the confirmed Bohol/Butuan service assignments are
    // documented in docs/branch-area-mapping.md. These are operational areas.
    public const AREAS = [
        'MITSUBISHI SUCAT' => 'NCR',
        'MITSUBISHI PASIG' => 'NCR',
        'MITSUBISHI QUEZON AVENUE' => 'NCR',
        'MITSUBISHI FAIRVIEW QC' => 'NCR',
        'MITSUBISHI GREENHILLS' => 'NCR',
        'MITSUBISHI GORORDO CEBU' => 'CEBU',
        'MITSUBISHI TALISAY NEGROS' => 'NEGROS',
        'MITSUBISHI VALENCIA' => 'CAGAYAN DE ORO',
        'MITSUBISHI MATINA DAVAO' => 'DAVAO',
        'MITSUBISHI BUHANGIN DAVAO' => 'DAVAO',
        'HONDA MANILA BAY' => 'NCR',
        'HONDA ALABANG' => 'NCR',
        'HONDA MAKATI' => 'NCR',
        'HONDA FAIRVIEW QC' => 'NCR',
        'HONDA MARCOS HIGHWAY' => 'NCR',
        'HONDA CAINTA' => 'SOUTH LUZON',
        'HONDA ISABELA' => 'ISABELA',
        'HONDA CEBU CITY' => 'CEBU',
        'HONDA TALISAY CEBU' => 'CEBU',
        'HONDA NEGROS' => 'NEGROS',
        'HONDA CAGAYAN DE ORO' => 'CAGAYAN DE ORO',
        'KIA SAN PABLO' => 'SOUTH LUZON',
        'KIA MANDAUE CEBU' => 'CEBU',
        'KIA CDO' => 'CAGAYAN DE ORO',
        'KIA MATINA' => 'DAVAO',
        'SUZUKI PASONG TAMO' => 'NCR',
        'SUZUKI SAN PABLO' => 'SOUTH LUZON',
        'SUZUKI STA. ROSA' => 'SOUTH LUZON',
        'SUZUKI PALAWAN' => 'PALAWAN',
        'HYUNDAI MAKATI' => 'NCR',
        'HYUNDAI MATINA DAVAO' => 'DAVAO',
        'HYUNDAI CEBU' => 'CEBU',
        'FUSO BATANGAS' => 'SOUTH LUZON',
        'MERCEDES-BENZ CEBU' => 'CEBU',
        'GEELY MANDALUYONG' => 'NCR',
        'GEELY CAINTA' => 'SOUTH LUZON',
        'GEELY TARLAC' => 'NORTH LUZON',
        'GEELY ANGELES' => 'NORTH LUZON',
        'GEELY BALIWAG' => 'NORTH LUZON',
        'GEELY DASMARINAS' => 'SOUTH LUZON',
        'GEELY LIPA' => 'SOUTH LUZON',
        'GEELY NAGA' => 'CAMARINES SUR',
        'GEELY MANDAUE' => 'CEBU',
        'GEELY GORORDO CEBU' => 'CEBU',
        'GEELY TAGUM' => 'DAVAO',
        'GEELY LANANG DAVAO' => 'DAVAO',
        'GEELY TALISAY' => 'CEBU',
        'OMODA & JAECOO ABAD SANTOS' => 'NCR',
        'OMODA & JAECOO CAINTA' => 'SOUTH LUZON',
        'OMODA & JAECOO GREENHILLS' => 'NCR',
        'OMODA & JAECOO MAKATI' => 'NCR',
        'OMODA & JAECOO LAS PINAS' => 'NCR',
        'OMODA & JAECOO BACOOR' => 'SOUTH LUZON',
        'OMODA & JAECOO CARMONA' => 'SOUTH LUZON',
        'OMODA & JAECOO LIPA' => 'SOUTH LUZON',
        'OMODA & JAECOO V RAMA CEBU' => 'CEBU',
        'OMODA & JAECOO MATINA DAVAO' => 'DAVAO',
        'OMODA & JAECOO TALISAY CEBU' => 'CEBU',
        'OMODA & JAECOO CAGAYAN DE ORO' => 'CAGAYAN DE ORO',
        'MG OTIS' => 'NCR',
        'MG BATANGAS' => 'SOUTH LUZON',
        'MG LAS PIÑAS' => 'NCR',
        'MG SAN PABLO' => 'SOUTH LUZON',
        'MG BOHOL' => 'CEBU',
        'MG MARILAO' => 'NORTH LUZON',
        'MG ANGELES' => 'NORTH LUZON',
        'MG GORORDO CEBU' => 'CEBU',
        'MG DUMAGUETE' => 'NEGROS',
        'MG BUTUAN' => 'CAGAYAN DE ORO',
        'VINFAST OTIS' => 'NCR',
        'VINFAST BACOLOD' => 'NEGROS',
        'VINFAST V RAMA' => 'CEBU',
        'VINFAST CDO' => 'CAGAYAN DE ORO',
        'CHANGAN BATANGAS' => 'SOUTH LUZON',
        'CHANGAN ANGELES' => 'NORTH LUZON',
        'CHANGAN BACOOR' => 'SOUTH LUZON',
        'JETOUR GAIA - BGC' => 'NCR',
        'JETOUR MANILA BAY' => 'NCR',
        'JETOUR CEBU' => 'CEBU',
        'BAIC MANILA BAY' => 'NCR',
        'BAIC BGC' => 'NCR',
        'LYNK & CO MAKATI' => 'NCR',
        'LYNK & CO CEBU' => 'CEBU',
        'LYNK & CO DAVAO' => 'DAVAO',
        'ICAR MAKATI' => 'NCR',
        'ICAR CEBU' => 'CEBU',
        'ICAR DAVAO' => 'DAVAO',
        'XPENG CEBU' => 'CEBU',
    ];

    private const ALIASES = [
        'MITSUBISHI FAIRVIEW' => 'MITSUBISHI FAIRVIEW QC',
        'MITSUBISHI QUEZON AVE' => 'MITSUBISHI QUEZON AVENUE',
        'MITSUBISHI QUEZON AVE.' => 'MITSUBISHI QUEZON AVENUE',
        'MITSUBISHI LEGASPI' => 'MITSUBISHI LEGAZPI',
        'MITSUBISHI PILI (CAMSUR)' => 'MITSUBISHI PILI',
        'MITSUBISHI GORORDO' => 'MITSUBISHI GORORDO CEBU',
        'MITSUBISHI TALISAY' => 'MITSUBISHI TALISAY NEGROS',
        'HONDA FAIRVIEW' => 'HONDA FAIRVIEW QC',
        'HONDA CARS MAKATI' => 'HONDA MAKATI',
        'HONDA CARS ALABANG' => 'HONDA ALABANG',
        'HONDA CARS FAIRVIEW' => 'HONDA FAIRVIEW QC',
        'HONDA CARS CEBU' => 'HONDA CEBU CITY',
        'HONDA CEBU' => 'HONDA CEBU CITY',
        'HONDA CARS TALISAY CEBU' => 'HONDA TALISAY CEBU',
        'HONDA CARS CAINTA' => 'HONDA CAINTA',
        'HONDA CARS MANILA BAY' => 'HONDA MANILA BAY',
        'HONDA CARS MARCOS HIGHWAY' => 'HONDA MARCOS HIGHWAY',
        'HONDA CARS ISABELA' => 'HONDA ISABELA',
        'HONDA CARS BACOLOD - TALISAY (NEGROS)' => 'HONDA NEGROS',
        'HONDA CARS LAS PIÑAS' => 'HONDA LAS PIÑAS',
        'HONDA CARS LAS PINAS' => 'HONDA LAS PIÑAS',
        'HONDA LAS PINAS' => 'HONDA LAS PIÑAS',
        'BRP ALABANG (HONDA)' => 'HONDA BRP ALABANG',
        'SUZUKI SANTA ROSA' => 'SUZUKI STA. ROSA',
        'SUZUKI STA ROSA' => 'SUZUKI STA. ROSA',
        'MG LAS PINAS' => 'MG LAS PIÑAS',
        'GEELY DASMARIÑAS' => 'GEELY DASMARINAS',
        'GEELY BALIUAG' => 'GEELY BALIWAG',
        'GEELY TALISAY CEBU' => 'GEELY TALISAY',
        'GEELY - FUSO LIPA' => 'FUSO LIPA',
        'FUSO BATANGAS' => 'FUSO LIPA',
        'JETOUR - BAIC BGC' => 'BAIC BGC',
        'JETOUR - BAIC MANILA BAY' => 'BAIC MANILA BAY',
        'JETOUR GORORDO' => 'JETOUR CEBU',
        'KIA DASMARIÑAS' => 'KIA DASMARINAS',
        'KIA GORORDO' => 'KIA GORORDO CEBU',
        'KIA TALISAY CEBU' => 'KIA TALISAY',
        'KIA MANDAUE' => 'KIA MANDAUE CEBU',
        'HYUNDAI MANDAUE' => 'HYUNDAI CEBU',
        'MERCEDES-BENZ CEBU' => 'MERCEDES BENZ CEBU',
        'MERCEDES-BENZ NRA' => 'MERCEDES BENZ CEBU',
        'MG/VINFAST GORORDO' => 'MG GORORDO CEBU',
        'OMODA JAECOO MAKATI' => 'OMODA & JAECOO MAKATI',
        'OMODA JAECOO ABAD SANTOS' => 'OMODA & JAECOO ABAD SANTOS',
        'OMODA JAECOO BACOOR' => 'OMODA & JAECOO BACOOR',
        'OMODA JAECOO GREENHILLS' => 'OMODA & JAECOO GREENHILLS',
        'OMODA | JAECOO CARMONA' => 'OMODA & JAECOO CARMONA',
        'OMODA JAECOO LIPA' => 'OMODA & JAECOO LIPA',
        'OMODA JAECOO V.RAMA' => 'OMODA & JAECOO V RAMA CEBU',
        'OJ ABAD SANTOS' => 'OMODA & JAECOO ABAD SANTOS',
        'OJ GREENHILLS' => 'OMODA & JAECOO GREENHILLS',
        'OJ PASONG TAMO' => 'OMODA & JAECOO PASONG TAMO',
        'OJ MAKATI' => 'OMODA & JAECOO MAKATI',
        'OJ BACOOR' => 'OMODA & JAECOO BACOOR',
        'OJ CARMONA' => 'OMODA & JAECOO CARMONA',
        'OJ LIPA' => 'OMODA & JAECOO LIPA',
        'OJ V. RAMA' => 'OMODA & JAECOO V RAMA CEBU',
        'OJ V RAMA' => 'OMODA & JAECOO V RAMA CEBU',
        'OJ TALISAY CEBU' => 'OMODA & JAECOO TALISAY CEBU',
        'OJ MATINA' => 'OMODA & JAECOO MATINA DAVAO',
        'OJ CDO' => 'OMODA & JAECOO CAGAYAN DE ORO',
        'OJ BUTUAN' => 'OMODA & JAECOO BUTUAN',
        'OJ KAUSWAGAN SALES' => 'OMODA & JAECOO KAUSWAGAN SALES',
        'MITSUBISHI CAMSUR' => 'MITSUBISHI PILI',
        'HONDA CAUAYAN' => 'HONDA ISABELA',
        'HONDA CAGAYAN' => 'HONDA CAGAYAN DE ORO',
        'HONDA BACOLOD' => 'HONDA NEGROS',
        'HONDA TALISAY' => 'HONDA TALISAY CEBU',
        'GEELY GORORDO' => 'GEELY GORORDO CEBU',
        'GEELY PAMPANGA' => 'GEELY ANGELES',
        'GEELY LANANG' => 'GEELY LANANG DAVAO',
        'SUZUKI MAKATI' => 'SUZUKI PASONG TAMO',
        'HYUNDAI MATINA' => 'HYUNDAI MATINA DAVAO',
        'HYUNDAI MANDAUE CEBU' => 'HYUNDAI CEBU',
        'ICAR MAKATI' => 'ICAUR MAKATI',
        'ICAR CEBU' => 'ICAUR CEBU',
        'ICAR DAVAO' => 'ICAUR DAVAO',
        'VINFAST V RAMA' => 'VINFAST V. RAMA',
    ];

    public const HISTORICAL_ROSTER = [
        ['brand' => 'KIA', 'branch' => 'KIA OTIS', 'region' => 'NCR', 'label' => 'Kia Otis'],
        ['brand' => 'KIA', 'branch' => 'KIA DASMARINAS', 'region' => 'SOUTH LUZON', 'label' => 'Kia Dasmarinas'],
        ['brand' => 'KIA', 'branch' => 'KIA TALISAY', 'region' => 'CEBU', 'label' => 'Kia Talisay'],
        ['brand' => 'MG', 'branch' => 'MG CEBU SOUTH', 'region' => 'CEBU', 'label' => 'MG Cebu South'],
        ['brand' => 'HONDA', 'branch' => 'HONDA LAS PIÑAS', 'region' => 'NCR', 'label' => 'Honda Las Piñas'],
        ['brand' => 'HONDA', 'branch' => 'HONDA BRP ALABANG', 'region' => 'NCR', 'label' => 'Honda BRP Alabang'],
        ['brand' => 'KIA', 'branch' => 'KIA GORORDO CEBU', 'region' => 'CEBU', 'label' => 'Kia Gorordo Cebu'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OMODA & JAECOO CAINTA', 'region' => 'SOUTH LUZON', 'label' => 'Omoda & Jaecoo Cainta'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OMODA & JAECOO LAS PINAS', 'region' => 'NCR', 'label' => 'Omoda & Jaecoo Las Pinas'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OMODA & JAECOO PASONG TAMO', 'region' => 'NCR', 'label' => 'OJ Pasong Tamo'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OMODA & JAECOO BUTUAN', 'region' => 'CAGAYAN DE ORO', 'label' => 'OJ Butuan'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OMODA & JAECOO KAUSWAGAN SALES', 'region' => 'CAGAYAN DE ORO', 'label' => 'OJ Kauswagan Sales'],
        ['brand' => 'MG', 'branch' => 'MG OTIS', 'region' => 'NCR', 'label' => 'MG Otis'],
        ['brand' => 'VINFAST', 'branch' => 'VINFAST GORORDO CEBU', 'region' => 'CEBU', 'label' => 'VinFast Gorordo Cebu'],
        ['brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI PILI', 'region' => 'CAMARINES SUR', 'label' => 'Mitsubishi Pili'],
        ['brand' => 'MITSUBISHI', 'branch' => 'MITSUBISHI LEGAZPI', 'region' => 'CAMARINES SUR', 'label' => 'Mitsubishi Legazpi'],
    ];

    public const DEALER_ROSTER = [
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Sucat', 'label' => 'Mitsubishi Sucat', 'region' => 'NCR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Quezon Ave.', 'label' => 'Mitsubishi Quezon Ave.', 'region' => 'NCR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Fairview', 'label' => 'Mitsubishi Fairview', 'region' => 'NCR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Pasig', 'label' => 'Mitsubishi Pasig', 'region' => 'NCR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Greenhills', 'label' => 'Mitsubishi Greenhills', 'region' => 'NCR'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Mandaluyong', 'label' => 'GEELY Mandaluyong', 'region' => 'NCR'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Abad Santos', 'label' => 'OJ Abad Santos', 'region' => 'NCR'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Greenhills', 'label' => 'OJ Greenhills', 'region' => 'NCR'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Pasong Tamo', 'label' => 'OJ Pasong Tamo', 'region' => 'NCR'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Makati', 'label' => 'OJ Makati', 'region' => 'NCR'],
        ['brand' => 'HYUNDAI', 'branch' => 'Hyundai Makati', 'label' => 'Hyundai Makati', 'region' => 'NCR'],
        ['brand' => 'MG', 'branch' => 'MG Las Pinas', 'label' => 'MG Las Pinas', 'region' => 'NCR'],
        ['brand' => 'VINFAST', 'branch' => 'Vinfast Otis', 'label' => 'Vinfast Otis', 'region' => 'NCR'],
        ['brand' => 'SUZUKI', 'branch' => 'Suzuki Makati', 'label' => 'Suzuki Makati', 'region' => 'NCR'],
        ['brand' => 'KIA', 'branch' => 'Kia Otis', 'label' => 'Kia Otis', 'region' => 'NCR'],
        ['brand' => 'HONDA', 'branch' => 'Honda Fairview', 'label' => 'Honda Fairview', 'region' => 'NCR'],
        ['brand' => 'HONDA', 'branch' => 'Honda Marcos Highway', 'label' => 'Honda Marcos Highway', 'region' => 'NCR'],
        ['brand' => 'HONDA', 'branch' => 'Honda Alabang', 'label' => 'Honda Alabang', 'region' => 'NCR'],
        ['brand' => 'HONDA', 'branch' => 'Honda Makati', 'label' => 'Honda Makati', 'region' => 'NCR'],
        ['brand' => 'HONDA', 'branch' => 'Honda Manila Bay', 'label' => 'Honda Manila Bay', 'region' => 'NCR'],
        ['brand' => 'JETOUR', 'branch' => 'Jetour GAIA - BGC', 'label' => 'Jetour GAIA - BGC', 'region' => 'NCR'],
        ['brand' => 'JETOUR', 'branch' => 'Jetour Manila Bay', 'label' => 'Jetour Manila Bay', 'region' => 'NCR'],
        ['brand' => 'BAIC', 'branch' => 'Baic Manila Bay', 'label' => 'Baic Manila Bay', 'region' => 'NCR'],
        ['brand' => 'BAIC', 'branch' => 'Baic BGC', 'label' => 'Baic BGC', 'region' => 'NCR'],
        ['brand' => 'LYNK & CO', 'branch' => 'Lynk & Co Makati', 'label' => 'Lynk & Co Makati', 'region' => 'NCR'],
        ['brand' => 'ICAR', 'branch' => 'ICAUR Makati', 'label' => 'ICAUR Makati', 'region' => 'NCR'],

        ['brand' => 'FUSO', 'branch' => 'FUSO Lipa', 'label' => 'FUSO Lipa', 'region' => 'SOUTH LUZON'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Cainta', 'label' => 'GEELY Cainta', 'region' => 'SOUTH LUZON'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Dasmarinas', 'label' => 'GEELY Dasmarinas', 'region' => 'SOUTH LUZON'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Lipa', 'label' => 'GEELY Lipa', 'region' => 'SOUTH LUZON'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Bacoor', 'label' => 'OJ Bacoor', 'region' => 'SOUTH LUZON'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Carmona', 'label' => 'OJ Carmona', 'region' => 'SOUTH LUZON'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Lipa', 'label' => 'OJ Lipa', 'region' => 'SOUTH LUZON'],
        ['brand' => 'KIA', 'branch' => 'Kia San Pablo', 'label' => 'Kia San Pablo', 'region' => 'SOUTH LUZON'],
        ['brand' => 'MG', 'branch' => 'MG San Pablo', 'label' => 'MG San Pablo', 'region' => 'SOUTH LUZON'],
        ['brand' => 'SUZUKI', 'branch' => 'Suzuki San Pablo', 'label' => 'Suzuki San Pablo', 'region' => 'SOUTH LUZON'],
        ['brand' => 'SUZUKI', 'branch' => 'Suzuki Sta. Rosa', 'label' => 'Suzuki Sta. Rosa', 'region' => 'SOUTH LUZON'],
        ['brand' => 'CHANGAN', 'branch' => 'Changan Bacoor', 'label' => 'Changan Bacoor', 'region' => 'SOUTH LUZON'],
        ['brand' => 'CHANGAN', 'branch' => 'Changan Batangas', 'label' => 'Changan Batangas', 'region' => 'SOUTH LUZON'],
        ['brand' => 'KIA', 'branch' => 'Kia Dasmarinas', 'label' => 'Kia Dasmarinas', 'region' => 'SOUTH LUZON'],
        ['brand' => 'MG', 'branch' => 'MG Batangas', 'label' => 'MG Batangas', 'region' => 'SOUTH LUZON'],
        ['brand' => 'HONDA', 'branch' => 'Honda Cainta', 'label' => 'Honda Cainta', 'region' => 'SOUTH LUZON'],

        ['brand' => 'GEELY', 'branch' => 'GEELY Pampanga', 'label' => 'GEELY Pampanga', 'region' => 'NORTH LUZON'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Tarlac', 'label' => 'GEELY Tarlac', 'region' => 'NORTH LUZON'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Baliwag', 'label' => 'GEELY Baliwag', 'region' => 'NORTH LUZON'],
        ['brand' => 'MG', 'branch' => 'MG Marilao', 'label' => 'MG Marilao', 'region' => 'NORTH LUZON'],
        ['brand' => 'CHANGAN', 'branch' => 'Changan Angeles', 'label' => 'Changan Angeles', 'region' => 'NORTH LUZON'],
        ['brand' => 'MG', 'branch' => 'MG Angeles', 'label' => 'MG Angeles', 'region' => 'NORTH LUZON'],

        ['brand' => 'SUZUKI', 'branch' => 'Suzuki Palawan', 'label' => 'Suzuki Palawan', 'region' => 'PALAWAN'],

        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Talisay Negros', 'label' => 'Mitsubishi Talisay Negros', 'region' => 'NEGROS'],
        ['brand' => 'MG', 'branch' => 'MG Dumaguete', 'label' => 'MG Dumaguete', 'region' => 'NEGROS'],
        ['brand' => 'VINFAST', 'branch' => 'Vinfast Bacolod', 'label' => 'Vinfast Bacolod', 'region' => 'NEGROS'],
        ['brand' => 'HONDA', 'branch' => 'Honda Bacolod', 'label' => 'Honda Bacolod', 'region' => 'NEGROS'],

        ['brand' => 'HONDA', 'branch' => 'Honda Cauayan', 'label' => 'Honda Cauayan', 'region' => 'ISABELA'],

        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Valencia', 'label' => 'Mitsubishi Valencia', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'MG', 'branch' => 'MG Butuan', 'label' => 'MG Butuan', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Butuan', 'label' => 'OJ Butuan', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ CDO', 'label' => 'OJ CDO', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Kauswagan Sales', 'label' => 'OJ Kauswagan Sales', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'VINFAST', 'branch' => 'Vinfast CDO', 'label' => 'Vinfast CDO', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'KIA', 'branch' => 'Kia CDO', 'label' => 'Kia CDO', 'region' => 'CAGAYAN DE ORO'],
        ['brand' => 'HONDA', 'branch' => 'Honda Cagayan', 'label' => 'Honda Cagayan', 'region' => 'CAGAYAN DE ORO'],

        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Matina Davao', 'label' => 'Mitsubishi Matina Davao', 'region' => 'DAVAO'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Buhangin Davao', 'label' => 'Mitsubishi Buhangin Davao', 'region' => 'DAVAO'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Lanang', 'label' => 'GEELY Lanang', 'region' => 'DAVAO'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Tagum', 'label' => 'GEELY Tagum', 'region' => 'DAVAO'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Matina', 'label' => 'OJ Matina', 'region' => 'DAVAO'],
        ['brand' => 'HYUNDAI', 'branch' => 'Hyundai Matina', 'label' => 'Hyundai Matina', 'region' => 'DAVAO'],
        ['brand' => 'KIA', 'branch' => 'Kia Matina', 'label' => 'Kia Matina', 'region' => 'DAVAO'],
        ['brand' => 'LYNK & CO', 'branch' => 'Lynk & Co Davao', 'label' => 'Lynk & Co Davao', 'region' => 'DAVAO'],
        ['brand' => 'ICAR', 'branch' => 'ICAUR Davao', 'label' => 'ICAUR Davao', 'region' => 'DAVAO'],

        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Talisay Cebu', 'label' => 'Mitsubishi Talisay Cebu', 'region' => 'CEBU'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Gorordo Cebu', 'label' => 'Mitsubishi Gorordo Cebu', 'region' => 'CEBU'],
        ['brand' => 'MG', 'branch' => 'MG Gorordo Cebu', 'label' => 'MG Gorordo Cebu', 'region' => 'CEBU'],
        ['brand' => 'MG', 'branch' => 'MG Bohol', 'label' => 'MG Bohol', 'region' => 'CEBU'],
        ['brand' => 'MG', 'branch' => 'MG Cebu South', 'label' => 'MG Cebu South', 'region' => 'CEBU'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Gorordo', 'label' => 'GEELY Gorordo', 'region' => 'CEBU'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Mandaue', 'label' => 'GEELY Mandaue', 'region' => 'CEBU'],
        ['brand' => 'GEELY', 'branch' => 'GEELY Talisay Cebu', 'label' => 'GEELY Talisay Cebu', 'region' => 'CEBU'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ V. Rama', 'label' => 'OJ V. Rama', 'region' => 'CEBU'],
        ['brand' => 'OMODA & JAECOO', 'branch' => 'OJ Talisay Cebu', 'label' => 'OJ Talisay Cebu', 'region' => 'CEBU'],
        ['brand' => 'HYUNDAI', 'branch' => 'Hyundai Mandaue Cebu', 'label' => 'Hyundai Mandaue Cebu', 'region' => 'CEBU'],
        ['brand' => 'VINFAST', 'branch' => 'Vinfast V. Rama', 'label' => 'Vinfast V. Rama', 'region' => 'CEBU'],
        ['brand' => 'KIA', 'branch' => 'Kia Mandaue', 'label' => 'Kia Mandaue', 'region' => 'CEBU'],
        ['brand' => 'KIA', 'branch' => 'Kia Talisay', 'label' => 'Kia Talisay', 'region' => 'CEBU'],
        ['brand' => 'MERCEDES-BENZ', 'branch' => 'Mercedes Benz Cebu', 'label' => 'Mercedes Benz Cebu', 'region' => 'CEBU'],
        ['brand' => 'HONDA', 'branch' => 'Honda Talisay', 'label' => 'Honda Talisay', 'region' => 'CEBU'],
        ['brand' => 'HONDA', 'branch' => 'Honda Cebu City', 'label' => 'Honda Cebu City', 'region' => 'CEBU'],
        ['brand' => 'JETOUR', 'branch' => 'Jetour Cebu', 'label' => 'Jetour Cebu', 'region' => 'CEBU'],
        ['brand' => 'LYNK & CO', 'branch' => 'Lynk & Co Cebu', 'label' => 'Lynk & Co Cebu', 'region' => 'CEBU'],
        ['brand' => 'ICAR', 'branch' => 'ICAUR Cebu', 'label' => 'ICAUR Cebu', 'region' => 'CEBU'],
        ['brand' => 'XPENG', 'branch' => 'Xpeng Cebu', 'label' => 'Xpeng Cebu', 'region' => 'CEBU'],

        ['brand' => 'GEELY', 'branch' => 'Geely Naga', 'label' => 'Geely Naga', 'region' => 'CAMARINES SUR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi CamSur', 'label' => 'Mitsubishi CamSur', 'region' => 'CAMARINES SUR'],
        ['brand' => 'MITSUBISHI', 'branch' => 'Mitsubishi Legazpi', 'label' => 'Mitsubishi Legazpi', 'region' => 'CAMARINES SUR'],
    ];

    private static ?array $cachedDealerEntries = null;
    private static ?array $cachedEntries = null;
    private static ?array $cachedBrands = null;
    private static ?array $cachedDealerBrands = null;
    private static ?array $cachedBuEntries = null;
    private static ?array $cachedCustomRows = null;
    private static ?array $cachedFindMap = null;

    public static function clearCache(): void
    {
        self::$cachedDealerEntries = null;
        self::$cachedEntries = null;
        self::$cachedBrands = null;
        self::$cachedDealerBrands = null;
        self::$cachedBuEntries = null;
        self::$cachedAreaOverrides = null;
        self::$cachedCustomRows = null;
        self::$cachedFindMap = null;
        try {
            \Illuminate\Support\Facades\Cache::forget('glps:custom_dealership_branches');
        } catch (\Throwable) {
        }
    }

    /** Single cached fetch of all custom dealership_branches rows (shared by brands, overrides, dealerEntries). */
    private static function customBranchRows(): array
    {
        if (self::$cachedCustomRows !== null) {
            return self::$cachedCustomRows;
        }

        $useSharedCache = false;
        try {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound('db') && $container->bound('config')) {
                $conn = \Illuminate\Support\Facades\DB::getDefaultConnection();
                $db = (string) config("database.connections.{$conn}.database", '');
                $useSharedCache = $db !== ':memory:' && ! str_contains($db, 'test');
            }
        } catch (\Throwable) {
            $useSharedCache = false;
        }

        if ($useSharedCache) {
            try {
                $cached = \Illuminate\Support\Facades\Cache::get('glps:custom_dealership_branches');
                if (is_array($cached)) {
                    return self::$cachedCustomRows = $cached;
                }
            } catch (\Throwable) {
            }
        }

        $rows = [];
        try {
            if (class_exists(\App\Models\DealershipBranch::class)
                && \Illuminate\Container\Container::getInstance()->bound('db')
                && SchemaCache::hasTable('dealership_branches')) {
                $rows = \App\Models\DealershipBranch::query()
                    ->get(['brand', 'branch', 'label', 'region'])
                    ->map(static fn ($b): array => [
                        'brand' => (string) $b->brand,
                        'branch' => (string) $b->branch,
                        'label' => (string) ($b->label ?: $b->branch),
                        'region' => (string) $b->region,
                    ])
                    ->all();
            }
        } catch (\Throwable) {
        }

        if ($useSharedCache) {
            try {
                \Illuminate\Support\Facades\Cache::put('glps:custom_dealership_branches', $rows, 300);
            } catch (\Throwable) {
            }
        }

        return self::$cachedCustomRows = $rows;
    }

    public static function brands(): array
    {
        if (self::$cachedBrands !== null) {
            return self::$cachedBrands;
        }

        $brands = self::BRANDS;
        $customBrands = array_filter(array_column(self::customBranchRows(), 'brand'));
        if ($customBrands !== []) {
            $brands = array_values(array_unique(array_merge($brands, $customBrands)));
        }

        return self::$cachedBrands = $brands;
    }

    /** Return all brands represented across the active dealership roster and custom branches. */
    public static function dealerBrands(): array
    {
        if (self::$cachedDealerBrands !== null) {
            return self::$cachedDealerBrands;
        }

        $brands = array_values(array_unique(array_merge(
            self::brands(),
            array_column(self::dealerEntries(), 'brand')
        )));

        return self::$cachedDealerBrands = $brands;
    }

    public static function areaFor(mixed $branch): ?string
    {
        return self::find($branch)['region'] ?? null;
    }

    public static function brandLabel(string $brand): string
    {
        return $brand === 'ICAR' ? 'iCAR' : $brand;
    }

    public static function entries(): array
    {
        if (self::$cachedEntries !== null) {
            return self::$cachedEntries;
        }

        $entries = [];
        foreach (self::AREAS as $branch => $region) {
            foreach (self::BRANDS as $brand) {
                if (str_starts_with($branch, $brand.' ')) {
                    $entries[] = [
                        'brand' => $brand, 'branch' => $branch, 'region' => $region,
                        'label' => $brand === 'ICAR' ? 'iCAR'.substr($branch, 4) : $branch,
                    ];
                    break;
                }
            }
        }

        return self::$cachedEntries = self::applyAreaOverrides($entries);
    }

    private static ?array $cachedAreaOverrides = null;

    /** Branch => area edited from Fees > Role Access (stored in dealership_branches). */
    public static function areaOverrides(): array
    {
        if (self::$cachedAreaOverrides !== null) {
            return self::$cachedAreaOverrides;
        }

        $overrides = [];
        foreach (self::customBranchRows() as $row) {
            $overrides[mb_strtoupper($row['branch'])] = $row['region'];
        }

        return self::$cachedAreaOverrides = $overrides;
    }

    private static function applyAreaOverrides(array $entries): array
    {
        $overrides = self::areaOverrides();
        if ($overrides === []) {
            return $entries;
        }
        foreach ($entries as &$entry) {
            $key = mb_strtoupper($entry['branch']);
            if (isset($overrides[$key])) {
                $entry['region'] = $overrides[$key];
            }
        }
        unset($entry);

        return $entries;
    }

    public static function dealerEntries(): array
    {
        if (self::$cachedDealerEntries !== null) {
            return self::$cachedDealerEntries;
        }

        $roster = self::DEALER_ROSTER;
        $custom = self::customBranchRows();
        if ($custom !== []) {
            $existingNames = array_fill_keys(array_map(fn ($e) => mb_strtoupper($e['branch']), $roster), true);
            foreach ($custom as $entry) {
                $upper = mb_strtoupper($entry['branch']);
                if (! isset($existingNames[$upper])) {
                    $roster[] = $entry;
                    $existingNames[$upper] = true;
                }
            }
        }

        return self::$cachedDealerEntries = self::applyAreaOverrides($roster);
    }

    public static function find(mixed $branch): ?array
    {
        if (! is_scalar($branch)) {
            return null;
        }
        $key = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $branch) ?? ''));
        $key = self::ALIASES[$key] ?? $key;

        if (self::$cachedFindMap === null) {
            $map = [];
            foreach (self::HISTORICAL_ROSTER as $entry) {
                $map[$entry['branch']] = $entry;
                $map[mb_strtoupper($entry['label'])] = $entry;
            }
            foreach (self::dealerEntries() as $entry) {
                $map[mb_strtoupper($entry['branch'])] = $entry;
                $map[mb_strtoupper($entry['label'])] = $entry;
            }
            foreach (self::entries() as $entry) {
                $map[$entry['branch']] = $entry;
                $map[mb_strtoupper($entry['label'])] = $entry;
            }
            self::$cachedFindMap = $map;
        }

        return self::$cachedFindMap[$key] ?? null;
    }

    public static function same(mixed $left, mixed $right): bool
    {
        $leftName = self::find($left)['branch'] ?? VehicleFields::normalizeBranch($left);
        $rightName = self::find($right)['branch'] ?? VehicleFields::normalizeBranch($right);

        return $leftName !== null && $rightName !== null && mb_strtoupper($leftName) === mb_strtoupper($rightName);
    }

    /** Include recognized historical names when matching an account's assigned branch. */
    public static function namesFor(mixed $branch): array
    {
        if (! is_scalar($branch) || trim((string) $branch) === '') {
            return [];
        }
        $original = (string) $branch;
        $entry = self::find($branch);
        if (! $entry) {
            return [$original];
        }

        $canonicalUpper = mb_strtoupper($entry['branch']);
        $labelUpper = isset($entry['label']) ? mb_strtoupper($entry['label']) : '';

        $dealerEntry = null;
        foreach (self::dealerEntries() as $dealer) {
            if (self::same($dealer['branch'], $entry['branch'])) {
                $dealerEntry = $dealer;
                break;
            }
        }

        $dealerUpper = isset($dealerEntry['branch']) ? mb_strtoupper($dealerEntry['branch']) : '';
        $aliases = array_keys(array_filter(self::ALIASES, function ($canonical) use ($canonicalUpper, $labelUpper, $dealerUpper) {
            $upper = mb_strtoupper($canonical);

            return $upper === $canonicalUpper
                || ($labelUpper !== '' && $upper === $labelUpper)
                || ($dealerUpper !== '' && $upper === $dealerUpper);
        }));

        $rawNames = array_filter([
            $entry['branch'],
            $entry['label'] ?? null,
            $dealerEntry['branch'] ?? null,
            $dealerEntry['label'] ?? null,
            ...$aliases,
            $original,
            VehicleFields::normalizeBranch($branch),
        ], fn ($value) => is_string($value) && trim($value) !== '');

        $expanded = [];
        foreach ($rawNames as $name) {
            $expanded[] = $name;
            $expanded[] = mb_strtoupper(str_replace('ñ', 'Ñ', trim($name)), 'UTF-8');
        }

        return array_values(array_unique($expanded));
    }

    /** Uppercase-Ñ normalized branch names for SQL IN matching across aliases. */
    public static function normalizedNamesFor(mixed $branch): array
    {
        return array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => mb_strtoupper(str_replace('ñ', 'Ñ', trim($name)), 'UTF-8'),
            self::namesFor($branch)
        ), static fn (string $name): bool => $name !== '')));
    }

    /**
     * Resolve all available Brand, Branch, and Region filter options strictly within a user's account scope.
     *
     * @param  iterable<int, mixed>  $observedBrands
     * @param  iterable<int, mixed>  $observedBranches
     * @param  iterable<int, mixed>  $observedRows
     * @return array{
     *     brands: list<string>,
     *     branches: list<string>,
     *     regions: list<string>,
     *     branch_catalog: list<array{branch: string, brands: list<string>, regions: list<string>}>,
     *     brand_regions: array<string, list<string>>
     * }
     */
    public static function filterOptionsFor(\App\Models\User $user, iterable $observedBrands = [], iterable $observedBranches = [], iterable $observedRows = []): array
    {
        $roster = self::dealerEntries();
        $canonicalRosterBranch = static function (array $entry) use ($roster): string {
            foreach ($roster as $dealer) {
                if (self::same($dealer['branch'], $entry['branch'])) {
                    return $dealer['branch'];
                }
            }

            return $entry['label'] ?? $entry['branch'];
        };

        $empty = [
            'brands' => [],
            'branches' => [],
            'regions' => [],
            'branch_catalog' => [],
            'brand_regions' => [],
        ];

        // Branch-scoped accounts (Dealers, GM): strictly their own branch, brand, and area.
        if ($user->isDealers() || $user->isGM()) {
            $area = $user->assignedArea();
            $entry = self::find($user->branch);
            if ($area === null || ! $entry || $entry['region'] !== $area) {
                return $empty;
            }
            if (filled($user->brand) && filled($entry['brand'] ?? null)
                && mb_strtoupper(VehicleBrands::normalize($user->brand)) !== mb_strtoupper(VehicleBrands::normalize($entry['brand']))) {
                return $empty;
            }
            $brand = mb_strtoupper(VehicleBrands::normalize($entry['brand']));
            $branch = $canonicalRosterBranch($entry);

            return [
                'brands' => [$brand],
                'branches' => [$branch],
                'regions' => [$area],
                'branch_catalog' => [['branch' => $branch, 'brands' => [$brand], 'regions' => [$area]]],
                'brand_regions' => [$brand => [$area]],
            ];
        }

        // Retired brand-scoped Dealer GM fallback.
        if ($user->isDealerGM()) {
            $brand = mb_strtoupper(VehicleBrands::normalize($user->brand));
            if ($brand === '') {
                return $empty;
            }
            $scoped = array_values(array_filter(
                $roster,
                static fn (array $entry): bool => mb_strtoupper(VehicleBrands::normalize($entry['brand'])) === $brand
            ));
            $catalogByKey = [];
            foreach ($scoped as $entry) {
                $upper = mb_strtoupper($entry['branch']);
                $catalogByKey[$upper] ??= ['branch' => $entry['branch'], 'brands' => [$brand], 'regions' => []];
                if (! in_array($entry['region'], $catalogByKey[$upper]['regions'], true)) {
                    $catalogByKey[$upper]['regions'][] = $entry['region'];
                }
            }
            uasort($catalogByKey, static fn (array $a, array $b): int => strnatcasecmp($a['branch'], $b['branch']));
            $branches = array_values(array_map(static fn (array $item): string => $item['branch'], $catalogByKey));
            $regions = array_values(array_unique(array_column($scoped, 'region')));

            return [
                'brands' => [$brand],
                'branches' => $branches,
                'regions' => $regions,
                'branch_catalog' => array_values($catalogByKey),
                'brand_regions' => [$brand => $regions],
            ];
        }

        // Area-scoped LTO accounts (LTO Staff & LTO Supervisor): strictly their accessible operational area(s).
        if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
            $allowedAreas = $user->accessibleAreas();
            if ($allowedAreas === []) {
                return $empty;
            }
        } elseif ($user->isCNC()) {
            $allowedAreas = $user->cncAreas();
            if ($allowedAreas === []) {
                return $empty;
            }
        } elseif ($user->isCentralAdmin() || $user->isLTOAdmin() || $user->isITAdmin()) {
            $allowedAreas = $user->accessibleAreas();
            if ($allowedAreas === []) {
                return $empty;
            }
        } else {
            $allowedAreas = array_keys(\App\Services\RfpRates::all());
        }

        $scopedEntries = array_values(array_filter(
            $roster,
            static fn (array $entry): bool => in_array($entry['region'], $allowedAreas, true)
        ));

        $brandMap = [];
        $brandRegionsMap = [];
        $catalogByKey = [];

        $recordBrandRegion = static function (string $brandName, ?string $regionName) use (&$brandMap, &$brandRegionsMap, $allowedAreas): void {
            if ($brandName === '') {
                return;
            }
            $brandMap[$brandName] = $brandName;
            $brandRegionsMap[$brandName] ??= [];
            if ($regionName !== null && $regionName !== '' && in_array($regionName, $allowedAreas, true)
                && ! in_array($regionName, $brandRegionsMap[$brandName], true)) {
                $brandRegionsMap[$brandName][] = $regionName;
            }
        };

        $addCatalogEntry = static function (string $branchName, string $brandName = '', ?string $regionName = null) use (&$catalogByKey, $allowedAreas, $recordBrandRegion): void {
            $upper = mb_strtoupper($branchName);
            $catalogByKey[$upper] ??= ['branch' => $branchName, 'brands' => [], 'regions' => []];
            if ($brandName !== '' && ! in_array($brandName, $catalogByKey[$upper]['brands'], true)) {
                $catalogByKey[$upper]['brands'][] = $brandName;
            }
            if ($regionName !== null && $regionName !== '' && in_array($regionName, $allowedAreas, true)
                && ! in_array($regionName, $catalogByKey[$upper]['regions'], true)) {
                $catalogByKey[$upper]['regions'][] = $regionName;
            }
            if ($brandName !== '') {
                $recordBrandRegion($brandName, $regionName);
            }
        };

        foreach ($scopedEntries as $entry) {
            $normalized = mb_strtoupper(VehicleBrands::normalize($entry['brand'] ?? ''));
            $addCatalogEntry($entry['branch'], $normalized, $entry['region']);
        }

        foreach ($observedRows as $row) {
            $rawBrand = is_array($row) ? ($row['brand'] ?? null) : ($row->brand ?? null);
            $rawBranch = is_array($row) ? ($row['branch'] ?? null) : ($row->branch ?? null);
            $rawRegion = is_array($row) ? ($row['region'] ?? null) : ($row->region ?? null);

            $obsBrand = is_scalar($rawBrand) ? mb_strtoupper(VehicleBrands::normalize((string) $rawBrand)) : '';
            $obsRegion = is_scalar($rawRegion) && trim((string) $rawRegion) !== ''
                ? \App\Services\RfpRates::canonicalArea((string) $rawRegion)
                : null;
            if ($obsRegion !== null && ! in_array($obsRegion, $allowedAreas, true)) {
                $obsRegion = null;
            }
            if ($obsBrand !== '') {
                $recordBrandRegion($obsBrand, $obsRegion);
            }

            if (! is_scalar($rawBranch)) {
                continue;
            }
            $trimmed = trim((string) $rawBranch);
            if ($trimmed === '') {
                continue;
            }
            $resolved = self::find($trimmed);
            if ($resolved !== null) {
                if (! in_array($resolved['region'], $allowedAreas, true)) {
                    continue;
                }
                $canonical = $canonicalRosterBranch($resolved);
                $resolvedBrand = filled($resolved['brand'] ?? null)
                    ? mb_strtoupper(VehicleBrands::normalize((string) $resolved['brand']))
                    : '';
                $addCatalogEntry($canonical, $resolvedBrand ?: $obsBrand, $resolved['region']);
                if ($obsBrand !== '' && $obsBrand !== $resolvedBrand) {
                    $addCatalogEntry($canonical, $obsBrand, $obsRegion ?: $resolved['region']);
                }
            } else {
                $addCatalogEntry($trimmed, $obsBrand, $obsRegion);
            }
        }

        foreach ($observedBrands as $rawBrand) {
            if (! is_scalar($rawBrand)) {
                continue;
            }
            $normalized = mb_strtoupper(VehicleBrands::normalize((string) $rawBrand));
            if ($normalized !== '') {
                $recordBrandRegion($normalized, null);
            }
        }

        foreach ($observedBranches as $rawBranch) {
            if (! is_scalar($rawBranch)) {
                continue;
            }
            $trimmed = trim((string) $rawBranch);
            if ($trimmed === '') {
                continue;
            }
            $resolved = self::find($trimmed);
            if ($resolved !== null) {
                if (! in_array($resolved['region'], $allowedAreas, true)) {
                    continue;
                }
                $canonical = $canonicalRosterBranch($resolved);
                $resolvedBrand = filled($resolved['brand'] ?? null)
                    ? mb_strtoupper(VehicleBrands::normalize((string) $resolved['brand']))
                    : '';
                $addCatalogEntry($canonical, $resolvedBrand, $resolved['region']);
            } else {
                $addCatalogEntry($trimmed);
            }
        }

        $brands = array_values($brandMap);
        sort($brands, SORT_STRING);

        uasort($catalogByKey, static fn (array $a, array $b): int => strnatcasecmp($a['branch'], $b['branch']));
        $branchCatalog = array_values($catalogByKey);
        $branches = array_values(array_map(static fn (array $item): string => $item['branch'], $branchCatalog));

        return [
            'brands' => $brands,
            'branches' => $branches,
            'regions' => array_values($allowedAreas),
            'branch_catalog' => $branchCatalog,
            'brand_regions' => $brandRegionsMap,
        ];
    }

    /** @return list<array{bu: string, business_unit: string, branch: string, label: string, brand: ?string, region: ?string}> */
    public static function buEntries(): array
    {
        if (self::$cachedBuEntries !== null) {
            return self::$cachedBuEntries;
        }

        $path = storage_path('app/dealer_reference.csv');
        if (! is_file($path)) {
            return self::$cachedBuEntries = [];
        }

        $mtime = @filemtime($path) ?: 0;
        $cacheKey = 'glps:bu_entries:'.$mtime.':'.md5(json_encode(self::areaOverrides()) ?: '');
        try {
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (is_array($cached)) {
                return self::$cachedBuEntries = $cached;
            }
        } catch (\Throwable) {
        }

        if (($handle = fopen($path, 'rb')) === false) {
            return self::$cachedBuEntries = [];
        }

        $entries = [];
        $seen = [];
        try {
            $header = fgetcsv($handle);
            if (! is_array($header)) {
                return self::$cachedBuEntries = [];
            }

            $normalizedHeaders = array_map(
                static fn ($cell): string => mb_strtolower(trim((string) $cell)),
                $header
            );
            $buIndex = array_search('bu', $normalizedHeaders, true);
            $detailIndex = array_search('detail description', $normalizedHeaders, true);
            $buIndex = is_int($buIndex) ? $buIndex : 5;
            $detailIndex = is_int($detailIndex) ? $detailIndex : 6;

            while (($row = fgetcsv($handle)) !== false) {
                $bu = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) ($row[$buIndex] ?? '')) ?? ''));
                $detail = trim(preg_replace('/\s+/u', ' ', (string) ($row[$detailIndex] ?? '')) ?? '');
                if ($bu === '' || $detail === '') {
                    continue;
                }

                $resolved = self::find($detail);
                $branch = $resolved['branch'] ?? mb_strtoupper($detail);
                $dedupeKey = $bu.'|'.mb_strtoupper($branch);
                if (isset($seen[$dedupeKey])) {
                    continue;
                }
                $seen[$dedupeKey] = true;

                $entries[] = [
                    'bu' => $bu,
                    'business_unit' => $detail,
                    'branch' => $branch,
                    'label' => $resolved['label'] ?? $detail,
                    'brand' => $resolved['brand'] ?? null,
                    'region' => $resolved['region'] ?? null,
                ];
            }
        } finally {
            fclose($handle);
        }

        try {
            \Illuminate\Support\Facades\Cache::put($cacheKey, $entries, 3600);
        } catch (\Throwable) {
        }

        return self::$cachedBuEntries = $entries;
    }

    /** @return list<string> */
    public static function allBuCodes(): array
    {
        $codes = array_values(array_unique(array_column(self::buEntries(), 'bu')));
        sort($codes, SORT_STRING);

        return $codes;
    }

    public static function buForBranch(mixed $branch): ?string
    {
        if (! is_scalar($branch) || trim((string) $branch) === '') {
            return null;
        }

        foreach (self::buEntries() as $entry) {
            if (self::same($entry['branch'], $branch) || self::same($entry['business_unit'], $branch)) {
                return $entry['bu'];
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function busForBrandArea(?string $brand, ?string $region): array
    {
        $normalizedBrand = $brand !== null ? VehicleBrands::normalize($brand) : null;
        $normalizedRegion = $region !== null ? VehicleFields::normalizeRegion($region) : null;
        if (! $normalizedBrand || ! $normalizedRegion) {
            return [];
        }

        $codes = [];
        foreach (self::buEntries() as $entry) {
            if ($entry['brand'] === $normalizedBrand && $entry['region'] === $normalizedRegion) {
                $codes[$entry['bu']] = $entry['bu'];
            }
        }

        $list = array_values($codes);
        sort($list, SORT_STRING);

        return $list;
    }

    /** @return list<array{bu: string, business_unit: string, branch: string, label: string, brand: ?string, region: ?string}> */
    public static function findByBu(mixed $bu): array
    {
        if (! is_scalar($bu)) {
            return [];
        }
        $key = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $bu) ?? ''));
        if ($key === '') {
            return [];
        }

        return array_values(array_filter(
            self::buEntries(),
            static fn (array $entry): bool => $entry['bu'] === $key
        ));
    }

    public static function locationErrors(mixed $branch, mixed $region, ?string $brand = null): array
    {
        $entry = self::find($branch);
        if (! $entry) {
            return ['branch' => 'Choose a branch from the available dealership list.'];
        }
        $errors = [];
        if ($brand !== null && VehicleBrands::normalize($brand) !== $entry['brand']) {
            $errors['branch'] = 'The selected branch belongs to '.$entry['brand'].'. Choose a matching brand and branch.';
        }
        if (VehicleFields::normalizeRegion($region) !== $entry['region']) {
            $errors['region'] = $entry['label'].' belongs to the '.$entry['region'].' area.';
        }

        return $errors;
    }
}
