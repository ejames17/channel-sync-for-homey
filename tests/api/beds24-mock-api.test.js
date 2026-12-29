import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';

const MOCK_PORT = 9999;
let server;

/**
 * Mock Beds24 API v2 local HTTP Server.
 *
 * Simulates authentication setup, token refreshes, and compressed daily rates calendar.
 */
test.before(() => {
	server = http.createServer((req, res) => {
		const parsedUrl = new URL(req.url || '', `http://localhost:${MOCK_PORT}`);
		const pathname = parsedUrl.pathname;
		const method = req.method;

		res.setHeader('Content-Type', 'application/json');

		// 1. Mock GET /authentication/setup (Invite Code Exchange)
		if (method === 'GET' && pathname === '/authentication/setup') {
			const inviteCode = req.headers['code'] || '';
			if (!inviteCode) {
				res.writeHead(400);
				res.end(JSON.stringify({ error: 'Missing invitation setup code' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				token: 'mock_access_token_abc123',
				expiresIn: 86400,
				refreshToken: 'mock_refresh_token_xyz789'
			}));
			return;
		}

		// 2. Mock GET /authentication/token (Token Refresh)
		if (method === 'GET' && pathname === '/authentication/token') {
			const refreshToken = req.headers['refreshtoken'] || '';
			if (!refreshToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Missing refreshToken header' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				token: 'mock_refreshed_access_token_456',
				expiresIn: 86400
			}));
			return;
		}

		// 3. Mock GET /inventory/rooms/calendar (Daily Pricing Calendar)
		if (method === 'GET' && pathname === '/inventory/rooms/calendar') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			const roomId = parsedUrl.searchParams.get('roomId') || '';
			const from = parsedUrl.searchParams.get('from') || '';
			const to = parsedUrl.searchParams.get('to') || '';

			if (!roomId || !from || !to) {
				res.writeHead(400);
				res.end(JSON.stringify({ error: 'Missing roomId, from, or to query parameters' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				success: true,
				data: [
					{
						roomId: parseInt(roomId, 10),
						propertyId: 74130,
						name: 'Mock Apartment Room',
						calendar: [
							{
								date: from,
								from: from,
								to: from,
								price1: 100.00
							},
							{
								date: to,
								from: to,
								to: to,
								price1: 107.00
							}
						]
					}
				]
			}));
			return;
		}

		// 4. Mock GET /properties (Beds24 Properties and Rooms)
		if (method === 'GET' && pathname === '/properties') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			const includeAllRooms = parsedUrl.searchParams.get('includeAllRooms') || '';
			if (includeAllRooms === 'true') {
				res.writeHead(200);
				res.end(JSON.stringify([
					{
						id: 74130,
						name: 'Gorgeous Studio in Midtown Manhattan',
						roomTypes: [
							{
								id: 170328,
								name: 'Apartment 4'
							}
						]
					}
				]));
			} else {
				res.writeHead(200);
				// To simulate the bug where rooms are not returned when using the incorrect/missing includeAllRooms parameter
				res.end(JSON.stringify([
					{
						id: 74130,
						name: 'Gorgeous Studio in Midtown Manhattan'
					}
				]));
			}
			return;
		}

		// 5. Mock POST /bookings (Beds24 API v2 Create or Update Bookings)
		if (method === 'POST' && pathname === '/bookings') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			let bodyStr = '';
			req.on('data', chunk => {
				bodyStr += chunk.toString();
			});
			req.on('end', () => {
				try {
					const body = JSON.parse(bodyStr || '[]');
					const bookings = Array.isArray(body) ? body : [body];

					if (bookings.length === 0 || !bookings[0].roomId) {
						res.writeHead(400);
						res.end(JSON.stringify({ error: 'Missing roomId in booking payload' }));
						return;
					}

					const results = bookings.map((b, index) => ({
						id: b.id || (98765400 + index + 1),
						bookingId: b.id || (98765400 + index + 1),
						roomId: b.roomId,
						status: b.status || 'confirmed',
						firstNight: b.firstNight,
						lastNight: b.lastNight,
						price: b.price,
						invoiceItems: b.invoiceItems || [],
						success: true
					}));

					res.writeHead(201);
					res.end(JSON.stringify(results));
				} catch (err) {
					res.writeHead(400);
					res.end(JSON.stringify({ error: 'Malformed JSON payload' }));
				}
			});
			return;
		}

		// Fallback for missing endpoints
		res.writeHead(404);
		res.end(JSON.stringify({ error: 'Endpoint not found' }));
	});

	server.listen(MOCK_PORT);
});

test.after(() => {
	server.close();
});

// =============================================================================
// NATIVE NODE.JS API TESTS
// =============================================================================

test('GET /authentication/setup - Valid exchange returns token layout', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/authentication/setup`, {
		headers: { 'code': 'valid_invite_code_123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.token, 'mock_access_token_abc123');
	assert.equal(data.expiresIn, 86400);
	assert.equal(data.refreshToken, 'mock_refresh_token_xyz789');
});

test('GET /authentication/setup - Missing header returns HTTP 400', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/authentication/setup`);
	assert.equal(res.status, 400);
	const data = await res.json();
	assert.ok(data.error.includes('Missing'));
});

test('GET /authentication/token - Valid refresh returns fresh credentials', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/authentication/token`, {
		headers: { 'refreshtoken': 'mock_refresh_token_xyz789' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.token, 'mock_refreshed_access_token_456');
	assert.equal(data.expiresIn, 86400);
});

test('GET /authentication/token - Missing refresh token returns HTTP 401', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/authentication/token`);
	assert.equal(res.status, 401);
	const data = await res.json();
	assert.ok(data.error.includes('Missing'));
});

test('GET /inventory/rooms/calendar - Valid token and query returns pricing matrices', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/inventory/rooms/calendar?roomId=170328&from=2026-09-01&to=2026-09-02`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.success, true);
	assert.ok(Array.isArray(data.data));
	
	const roomData = data.data[0];
	assert.equal(roomData.roomId, 170328);
	assert.equal(roomData.calendar[0].date, '2026-09-01');
	assert.equal(roomData.calendar[1].date, '2026-09-02');
	assert.equal(roomData.calendar[0].price1, 100);
	assert.equal(roomData.calendar[1].price1, 107);
});

test('GET /inventory/rooms/calendar - Missing token returns HTTP 401 Unauthorized', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/inventory/rooms/calendar?roomId=170328&from=2026-09-01&to=2026-09-02`);
	assert.equal(res.status, 401);
	const data = await res.json();
	assert.ok(data.error.includes('Unauthorized'));
});

test('GET /properties - with includeAllRooms=true returns properties and rooms', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/properties?includeAllRooms=true`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.ok(Array.isArray(data));
	assert.equal(data[0].id, 74130);
	assert.ok(Array.isArray(data[0].roomTypes));
	assert.equal(data[0].roomTypes[0].id, 170328);
	assert.equal(data[0].roomTypes[0].name, 'Apartment 4');
});

test('GET /properties - with incorrect or missing includeAllRooms parameter does not return rooms list', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/properties?includeRooms=true`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.ok(Array.isArray(data));
	assert.equal(data[0].id, 74130);
	assert.equal(data[0].roomTypes, undefined);
});

// =============================================================================
// BIDIRECTIONAL RESERVATION & WEBHOOK SYNC TESTS
// =============================================================================

test('POST /bookings - Valid direct website booking with invoice items returns 201 Created and booking ID', async () => {
	const bookingPayload = [
		{
			roomId: 170328,
			status: 'confirmed',
			firstNight: '2026-11-01',
			lastNight: '2026-11-04',
			arrival: '2026-11-01',
			departure: '2026-11-05',
			numAdult: 2,
			guestFirstName: 'Jane',
			guestLastName: 'Doe',
			guestEmail: 'jane.doe@example.com',
			guestPhone: '+1-555-0199',
			price: 450.00,
			invoiceItems: [
				{
					type: 'charge',
					description: 'Direct Website Reservation #1042',
					amount: 450.00,
					qty: 1
				},
				{
					type: 'payment',
					description: 'Upfront Payment Received',
					amount: 225.00
				}
			]
		}
	];

	const res = await fetch(`http://localhost:${MOCK_PORT}/bookings`, {
		method: 'POST',
		headers: {
			'token': 'mock_access_token_abc123',
			'Content-Type': 'application/json'
		},
		body: JSON.stringify(bookingPayload)
	});

	assert.equal(res.status, 201);
	const data = await res.json();
	assert.ok(Array.isArray(data));
	assert.equal(data.length, 1);
	assert.equal(data[0].roomId, 170328);
	assert.equal(data[0].status, 'confirmed');
	assert.ok(data[0].bookingId > 0);
	assert.equal(data[0].invoiceItems.length, 2);
	assert.equal(data[0].invoiceItems[0].type, 'charge');
	assert.equal(data[0].invoiceItems[1].type, 'payment');
});

test('POST /bookings - Missing token returns HTTP 401 Unauthorized', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/bookings`, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify([{ roomId: 170328 }])
	});

	assert.equal(res.status, 401);
	const data = await res.json();
	assert.ok(data.error.includes('Unauthorized'));
});

test('POST /bookings - Missing roomId returns HTTP 400 Bad Request', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/bookings`, {
		method: 'POST',
		headers: {
			'token': 'mock_access_token_abc123',
			'Content-Type': 'application/json'
		},
		body: JSON.stringify([{ guestFirstName: 'No Room' }])
	});

	assert.equal(res.status, 400);
	const data = await res.json();
	assert.ok(data.error.includes('Missing roomId'));
});

test('Webhook Processing - Parses Version 2 Webhook and correctly maps "new" booking to confirmed status', () => {
	const webhookPayload = {
		id: 88765432,
		roomId: '170328',
		status: 'new',
		firstNight: '2026-11-10',
		lastNight: '2026-11-13',
		arrival: '2026-11-10',
		departure: '2026-11-14',
		price: 320.00,
		guestFirstName: 'Alex',
		guestLastName: 'Smith',
		guestEmail: 'alex@example.com'
	};

	// Status mapping logic test: Beds24 'new' and 'confirmed' both map to Homey 'booked'
	const isCancelled = webhookPayload.status.toLowerCase() === 'cancelled';
	const homeyStatus = isCancelled ? 'cancelled' : 'booked';

	assert.equal(homeyStatus, 'booked');
	assert.equal(webhookPayload.id, 88765432);
	assert.equal(webhookPayload.firstNight, '2026-11-10');
	assert.equal(webhookPayload.departure, '2026-11-14');
});

test('Webhook Processing - Beds24 double webhook ("new" followed by "confirmed") idempotency maintains single reservation state', () => {
	// Simulated database/post meta store
	const localReservations = new Map();

	function processWebhook(item) {
		const beds24Id = item.id;
		const isCancelled = item.status.toLowerCase() === 'cancelled';
		const homeyStatus = isCancelled ? 'cancelled' : 'booked';

		if (localReservations.has(beds24Id)) {
			// Existing booking: update status idempotently, do not duplicate
			const existing = localReservations.get(beds24Id);
			existing.beds24_status = item.status;
			existing.homey_status = homeyStatus;
			existing.action = 'updated';
			return existing;
		}

		// New booking
		const newRecord = {
			reservation_id: 1050 + localReservations.size,
			beds24_id: beds24Id,
			beds24_status: item.status,
			homey_status: homeyStatus,
			action: 'created'
		};
		localReservations.set(beds24Id, newRecord);
		return newRecord;
	}

	// 1. Beds24 dispatches initial 'new' webhook
	const hook1 = { id: 776655, roomId: '170328', status: 'new', firstNight: '2026-12-01', lastNight: '2026-12-05' };
	const res1 = processWebhook(hook1);
	assert.equal(res1.action, 'created');
	assert.equal(res1.homey_status, 'booked');
	assert.equal(localReservations.size, 1);

	// 2. Beds24 rapidly dispatches second 'confirmed' webhook (admin opened/viewed in dashboard)
	const hook2 = { id: 776655, roomId: '170328', status: 'confirmed', firstNight: '2026-12-01', lastNight: '2026-12-05' };
	const res2 = processWebhook(hook2);
	assert.equal(res2.action, 'updated');
	assert.equal(res2.homey_status, 'booked');
	assert.equal(res2.beds24_status, 'confirmed');

	// Reservation count must strictly remain 1 (no duplicates created)
	assert.equal(localReservations.size, 1);
	assert.equal(res1.reservation_id, res2.reservation_id);
});

test('Webhook Processing - Cancellation status correctly maps to cancelled and releases calendar dates', () => {
	// Initial reservation on listing
	let listingCalendar = {
		1793404800: 1055, // 2026-11-10
		1793491200: 1055, // 2026-11-11
		1793577600: 1055, // 2026-11-12
		1793664000: 1055  // 2026-11-13
	};

	const cancellationWebhook = {
		id: 998877,
		roomId: '170328',
		status: 'cancelled',
		firstNight: '2026-11-10',
		lastNight: '2026-11-13'
	};

	const isCancelled = cancellationWebhook.status.toLowerCase() === 'cancelled';
	assert.equal(isCancelled, true);

	// Release dates for reservation 1055
	for (const ts in listingCalendar) {
		if (listingCalendar[ts] === 1055) {
			delete listingCalendar[ts];
		}
	}

	assert.equal(Object.keys(listingCalendar).length, 0);
});

test('Webhook Processing - Circular redundancy prevention ignores recently pushed website bookings', () => {
	const now = Math.floor(Date.now() / 1000);
	const reservationMeta = {
		origin: 'homey',
		last_pushed: now - 15 // pushed 15 seconds ago from website
	};

	function shouldDisregardWebhook(meta) {
		const currentTime = Math.floor(Date.now() / 1000);
		if (meta.origin === 'homey' && (currentTime - meta.last_pushed) < 60) {
			return true; // Disregard circular echo
		}
		return false;
	}

	assert.equal(shouldDisregardWebhook(reservationMeta), true);

	// If pushed 100 seconds ago, it is an external update and should be processed
	const olderMeta = { origin: 'homey', last_pushed: now - 100 };
	assert.equal(shouldDisregardWebhook(olderMeta), false);
});

test('Date Boundary Calculation - Off-by-one verification for firstNight to lastNight nightly calculation', () => {
	const firstNight = '2026-11-01';
	const lastNight = '2026-11-04';

	// Check-in is firstNight
	const checkIn = new Date(`${firstNight}T00:00:00Z`);
	
	// Check-out is day after lastNight
	const lastNightDate = new Date(`${lastNight}T00:00:00Z`);
	const checkOut = new Date(lastNightDate.getTime() + 24 * 60 * 60 * 1000);

	const nights = [];
	const current = new Date(checkIn.getTime());

	while (current < checkOut) {
		nights.push(current.toISOString().slice(0, 10));
		current.setUTCDate(current.getUTCDate() + 1);
	}

	// 4 nights: Nov 1, Nov 2, Nov 3, Nov 4 (Checkout is Nov 5)
	assert.equal(nights.length, 4);
	assert.equal(nights[0], '2026-11-01');
	assert.equal(nights[3], '2026-11-04');
	assert.equal(checkOut.toISOString().slice(0, 10), '2026-11-05');
});

