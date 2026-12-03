import assert from 'node:assert/strict';
import test from 'node:test';

function setupCascadingEngine(initialBranches, allRegions, initialBrands) {
    const dealerBranches = [...initialBranches];
    const regions = [...allRegions];
    let brands = [...initialBrands];
    dealerBranches.forEach(entry => {
        if (entry.brand && !brands.includes(entry.brand)) {
            brands.push(entry.brand);
        }
    });
    brands.sort((a, b) => a.localeCompare(b));

    const regionEl = {
        value: '',
        options: [],
        innerHTML: '',
        appendChild(opt) { this.options.push(opt); },
    };
    const brandEl = {
        value: '',
        options: [],
        innerHTML: '',
        appendChild(opt) { this.options.push(opt); },
    };
    const branchEl = {
        value: '',
        options: [],
        innerHTML: '',
        appendChild(opt) { this.options.push(opt); },
    };

    function sync(changedField = null) {
        if (changedField === 'branch' && branchEl.value) {
            const found = dealerBranches.find(b => b.branch.toUpperCase() === branchEl.value.trim().toUpperCase());
            if (found) {
                regionEl.value = found.region;
                brandEl.value = found.brand;
            }
        }

        let selectedRegion = regionEl.value;
        let selectedBrand = brandEl.value;
        let selectedBranch = branchEl.value;

        if (changedField === 'brand') {
            const branchesForBrand = selectedBrand
                ? dealerBranches.filter(b => b.brand === selectedBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            if (selectedRegion && !compatibleRegions.has(selectedRegion)) {
                selectedRegion = '';
                regionEl.value = '';
            }

            regionEl.options = [{ value: '', text: 'Select Area / Region' }];
            regions.forEach(r => {
                if (!selectedBrand || compatibleRegions.has(r)) {
                    regionEl.options.push({ value: r, text: r });
                }
            });
            regionEl.value = selectedRegion;

            const branchesInRegion = selectedRegion 
                ? dealerBranches.filter(b => b.region === selectedRegion) 
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            brandEl.options = [{ value: '', text: 'None / Corporate' }];
            brands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    brandEl.options.push({ value: b, text: b });
                }
            });
            brandEl.value = selectedBrand;
        } else {
            const branchesInRegion = selectedRegion 
                ? dealerBranches.filter(b => b.region === selectedRegion) 
                : dealerBranches;
            const compatibleBrands = new Set(branchesInRegion.map(b => b.brand));

            if (selectedBrand && !compatibleBrands.has(selectedBrand)) {
                selectedBrand = '';
                brandEl.value = '';
            }

            brandEl.options = [{ value: '', text: 'None / Corporate' }];
            brands.forEach(b => {
                if (!selectedRegion || compatibleBrands.has(b)) {
                    brandEl.options.push({ value: b, text: b });
                }
            });
            brandEl.value = selectedBrand;

            const activeBrand = brandEl.value;
            const branchesForBrand = activeBrand
                ? dealerBranches.filter(b => b.brand === activeBrand)
                : dealerBranches;
            const compatibleRegions = new Set(branchesForBrand.map(b => b.region));

            regionEl.options = [{ value: '', text: 'Select Area / Region' }];
            regions.forEach(r => {
                if (!activeBrand || compatibleRegions.has(r)) {
                    regionEl.options.push({ value: r, text: r });
                }
            });
            regionEl.value = selectedRegion;
        }

        const finalRegion = regionEl.value;
        const finalBrand = brandEl.value;

        const compatibleBranches = dealerBranches.filter(b => {
            const matchRegion = !finalRegion || b.region === finalRegion;
            const matchBrand = !finalBrand || b.brand === finalBrand;
            return matchRegion && matchBrand;
        });

        branchEl.options = [{ value: '', text: 'Select Branch / Office' }];
        compatibleBranches.forEach(b => {
            branchEl.options.push({ value: b.branch, text: b.label || b.branch, region: b.region, brand: b.brand });
        });

        if (selectedBranch && compatibleBranches.some(b => b.branch.toUpperCase() === selectedBranch.toUpperCase())) {
            branchEl.value = selectedBranch;
        } else {
            branchEl.value = '';
        }
    }

    function addBranch(newBranch) {
        dealerBranches.push(newBranch);
        if (newBranch.brand && !brands.includes(newBranch.brand)) {
            brands.push(newBranch.brand);
            brands.sort((a, b) => a.localeCompare(b));
        }
        regionEl.value = newBranch.region;
        brandEl.value = newBranch.brand;
        branchEl.value = newBranch.branch;
        sync('branch');
        branchEl.value = newBranch.branch;
    }

    sync();

    return {
        regionEl, brandEl, branchEl, sync, addBranch, dealerBranches,
    };
}

const sampleBranches = [
    { branch: 'Mitsubishi Sucat', region: 'NCR', brand: 'MITSUBISHI' },
    { branch: 'Honda Makati', region: 'NCR', brand: 'HONDA' },
    { branch: 'Honda Cebu City', region: 'CEBU', brand: 'HONDA' },
    { branch: 'Mitsubishi Gorordo Cebu', region: 'CEBU', brand: 'MITSUBISHI' },
    { branch: 'Suzuki Palawan', region: 'PALAWAN', brand: 'SUZUKI' },
];

const sampleRegions = ['NCR', 'CEBU', 'PALAWAN'];
const sampleBrands = ['MITSUBISHI', 'HONDA', 'SUZUKI'];

test('selecting an area region restricts branches and brands to that region only', () => {
    const ctx = setupCascadingEngine(sampleBranches, sampleRegions, sampleBrands);

    // Initial state: all branches available
    assert.equal(ctx.branchEl.options.length, 6); // 1 blank + 5 branches

    // Select CEBU
    ctx.regionEl.value = 'CEBU';
    ctx.sync('region');

    // Only Cebu branches
    const branchValues = ctx.branchEl.options.map(o => o.value).filter(Boolean);
    assert.deepEqual(branchValues, ['Honda Cebu City', 'Mitsubishi Gorordo Cebu']);

    // Only Cebu brands
    const brandValues = ctx.brandEl.options.map(o => o.value).filter(Boolean);
    assert.deepEqual(brandValues, ['HONDA', 'MITSUBISHI']);
    assert.ok(!brandValues.includes('SUZUKI'));
});

test('selecting a brand restricts regions and branches to that brand', () => {
    const ctx = setupCascadingEngine(sampleBranches, sampleRegions, sampleBrands);

    // Select SUZUKI
    ctx.brandEl.value = 'SUZUKI';
    ctx.sync('brand');

    // Only Suzuki branches
    const branchValues = ctx.branchEl.options.map(o => o.value).filter(Boolean);
    assert.deepEqual(branchValues, ['Suzuki Palawan']);

    // Only Palawan in regions
    const regionValues = ctx.regionEl.options.map(o => o.value).filter(Boolean);
    assert.deepEqual(regionValues, ['PALAWAN']);
});

test('selecting a branch adjusts both region and brand automatically', () => {
    const ctx = setupCascadingEngine(sampleBranches, sampleRegions, sampleBrands);

    ctx.branchEl.value = 'Honda Cebu City';
    ctx.sync('branch');

    assert.equal(ctx.regionEl.value, 'CEBU');
    assert.equal(ctx.brandEl.value, 'HONDA');
    assert.equal(ctx.branchEl.value, 'Honda Cebu City');
});

test('adding a new branch immediately adds it to the dropdown and selects it with region and brand', () => {
    const ctx = setupCascadingEngine(sampleBranches, sampleRegions, sampleBrands);

    ctx.addBranch({
        branch: 'Toyota Pasig',
        region: 'NCR',
        brand: 'TOYOTA',
        label: 'Toyota Pasig',
    });

    assert.equal(ctx.branchEl.value, 'Toyota Pasig');
    assert.equal(ctx.regionEl.value, 'NCR');
    assert.equal(ctx.brandEl.value, 'TOYOTA');

    const branchValues = ctx.branchEl.options.map(o => o.value).filter(Boolean);
    assert.ok(branchValues.includes('Toyota Pasig'));
});
