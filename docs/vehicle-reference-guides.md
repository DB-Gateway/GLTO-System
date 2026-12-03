# Vehicle reference guides

The Excel download in the website's import help contains two sheets:

1. **Proposed template** — the original import columns, with blank vehicle rows and preserved identifier/date formatting.
2. **Branch - Guide** — all 88 branches, grouped by the 17 brands, with their assigned service areas.

Only Proposed template is imported. The minimum five distinct CS numbers, approved location combinations, and exact For Request/Closed statuses remain enforced on the server. Model and color have no preset restrictions during import and can be entered freely.

## Researched additions

Checked 2026-10-21. The supplement adds 32 model entries across the five previously empty brands: FUSO, iCAR, VinFast, Lynk & Co, and XPENG. Its 77 model/color combinations are published Philippine references, not a promise of dealer inventory or every trim's paint availability. Existing models, recorded colors, and GLS catalog entries remain available separately.

The source-controlled dataset is `database/data/vehicle_catalog_supplement.json`; `App\Support\VehicleCatalog` provides model/color metadata. `VehicleBrands` merges these models into the form, import recognition, and guides. They are kept out of the fee seeding list: this update does not create estimated registration fees for the new models.

- **iCAR** keeps the user's existing brand preset. The official Philippine site now uses **iCAUR**. V23 and V27 use the exterior palettes on the [PH V23](https://www.icaurglobal.com/ph/iCAURV23/) and [PH V27](https://www.icaurglobal.com/ph/iCAURV27/) pages. Colors are published at model level; V27's listed Classic, Premium, and Flagship variants do not establish a color allocation per trim.
- **FUSO** models follow the [official Philippine lineup](https://fuso.com.ph/models/). Most local product specifications do not publish paint palettes, so those color lists remain empty and permit manual color entry. White is included only for exact models documented in the [official 2023 PH event report](https://fuso.com.ph/fuso-fuel-eco-run-challenge-trucks/), with historical notes. Cab and separately specified bodywork need dealer confirmation.
- **VinFast** follows the [PH price list](https://vinfastauto.ph/en/price-list), official model pages and PH reservation configurations. Published model-wide palettes and live reservation choices can differ by year or stock; the guide notes this. VF 8 is not added without current official PH evidence.
- **Lynk & Co** 02 and 08 use the current official [PH 02](https://www.lynkco.com/en-ph/lynkco02) and [PH 08](https://www.lynkco.com/en-ph/lynkco08) exterior palettes. Earlier distributor references for 01, 03+, and 06 are labeled as prior references, not current stock. The earlier 05 model has no confirmed local color list. Each row links its source; the JSON retains all supporting URLs.
- **XPENG** L03 and X9 use their official Philippine [L03](https://www.xpeng.com/ph/model/L03) and [X9](https://www.xpeng.com/ph/model/X9) pages and linked local brochures. X9's additional webpage-only Silver Frost is noted for confirmation rather than treated as brochure-confirmed. G6 and 900 are not added from other countries' catalogs.

Source links and concise availability notes appear in Vehicle - Guide. A blank color cell means local paint information was not published; it does not mean the model has no colors. Existing GLS entries are labeled as existing catalog data rather than newly web-verified information.
