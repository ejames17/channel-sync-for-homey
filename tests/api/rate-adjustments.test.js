import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import path from 'node:path';

/**
 * Mirrors the admin live rate preview calculator to verify JS/PHP calculation parity.
 */
function computeAdjustedRatePreview(rawRate, mode, value, rounding, minFloor) {
	if (mode === 'exclude') {
		return { rate: rawRate, clamped: false, reason: '' };
	}
	const numVal = Number.isFinite(parseFloat(value)) ? parseFloat(value) : 0;
	let computed = mode === 'fixed' ? rawRate + numVal : rawRate * (1 + numVal / 100);
	computed = Math.round(computed * 1000000) / 1000000;

	let adjusted;
	if (rounding === 'floor') {
		adjusted = Math.floor(computed);
	} else if (rounding === 'ceil') {
		adjusted = Math.ceil(computed);
	} else if (rounding === 'exact') {
		adjusted = Math.round(computed * 100) / 100;
	} else {
		adjusted = Math.round(computed);
	}

	let clamped = false;
	let reason = '';
	const floorNum = parseFloat(minFloor);
	if (Number.isFinite(floorNum) && floorNum > 0 && adjusted < floorNum) {
		adjusted = floorNum;
		clamped = true;
		reason = 'floor';
	}
	if (adjusted <= 0) {
		adjusted = rounding === 'exact' ? 0.01 : 1.0;
		clamped = true;
		reason = 'non_positive';
	}

	return { rate: adjusted, clamped, reason };
}

test('PHP Unit & Integration Suite - Homey_Channel_Sync_Rate_Adjuster & Cron Sync Pipeline', () => {
	const phpTestPath = path.resolve(process.cwd(), 'tests/unit/rate-adjuster.test.php');
	const output = execFileSync('php', [phpTestPath], { encoding: 'utf8' });
	assert.ok(output.includes('0 failed'), `Expected 0 PHP test failures, got:\n${output}`);
});

test('Admin Live Preview Calculator - Parity with PHP rounding, markups, discounts, and floor clamping', () => {
	assert.equal(computeAdjustedRatePreview(100, 'percentage', -20, 'nearest', '').rate, 80);
	assert.equal(computeAdjustedRatePreview(118, 'percentage', -20, 'nearest', '').rate, 94);
	assert.equal(computeAdjustedRatePreview(118, 'percentage', -20, 'ceil', '').rate, 95);
	assert.equal(computeAdjustedRatePreview(118, 'percentage', -20, 'exact', '').rate, 94.4);
	assert.equal(computeAdjustedRatePreview(110, 'percentage', 10, 'ceil', '').rate, 121);
	assert.equal(computeAdjustedRatePreview(100, 'fixed', -15, 'nearest', '').rate, 85);
	assert.equal(computeAdjustedRatePreview(100, 'fixed', 10, 'nearest', '').rate, 110);

	const clampedFloor = computeAdjustedRatePreview(60, 'percentage', -30, 'nearest', '50');
	assert.equal(clampedFloor.rate, 50);
	assert.equal(clampedFloor.clamped, true);
	assert.equal(clampedFloor.reason, 'floor');

	const clampedNonPos = computeAdjustedRatePreview(100, 'percentage', -120, 'nearest', '');
	assert.equal(clampedNonPos.rate, 1);
	assert.equal(clampedNonPos.clamped, true);
	assert.equal(clampedNonPos.reason, 'non_positive');

	const excluded = computeAdjustedRatePreview(118, 'exclude', -20, 'nearest', '50');
	assert.equal(excluded.rate, 118);
	assert.equal(excluded.clamped, false);
});

test('Promo Code Stacking Compounding - -20% web rate adjustment + 20% promo code compounds to 36% total discount', () => {
	const rawRate = 100;
	const webAdjusted = computeAdjustedRatePreview(rawRate, 'percentage', -20, 'exact', '').rate;
	const afterPromo = webAdjusted * (1 - 0.20);
	const effectiveDiscountPct = Math.round(((rawRate - afterPromo) / rawRate) * 100);

	assert.equal(webAdjusted, 80);
	assert.equal(afterPromo, 64);
	assert.equal(effectiveDiscountPct, 36);
});

test('Direct Booking Nights Savings - Computes raw PMS vs adjusted direct stay subtotal difference', () => {
	// 3-night stay: raw PMS rates ($100, $100, $106 = $306), adjusted (-15% nearest: $85, $85, $90 = $260)
	const rawNights = [100, 100, 106];
	const adjNights = rawNights.map((r) => computeAdjustedRatePreview(r, 'percentage', -15, 'nearest', '').rate);

	const totalRaw = rawNights.reduce((a, b) => a + b, 0);
	const totalAdj = adjNights.reduce((a, b) => a + b, 0);
	const directWebRateSavings = Math.round((totalRaw - totalAdj) * 100) / 100;

	assert.equal(totalRaw, 306);
	assert.equal(totalAdj, 260);
	assert.equal(directWebRateSavings, 46);
});
