import test from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { execFileSync } from 'node:child_process';
import path from 'node:path';

const MOCK_PORT = 9999;
let server;

/**
 * Mock Beds24 API v2 local HTTP Server.
 *
 * Simulates authentication setup, token refreshes, token details, properties,
 * compressed daily rates calendar, GET /bookings, and POST /bookings (multiplePostResponse).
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

		// 2b. Mock GET /authentication/details (Token Scopes)
		if (method === 'GET' && pathname === '/authentication/details') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				validToken: true,
				token: {
					ownerId: 12345,
					scopes: ['all:bookings', 'all:bookings-personal', 'all:bookings-financial', 'all:inventory', 'all:properties'],
					linkedProperties: true,
					onlyPropertyId: null
				}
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
				res.end(JSON.stringify([
					{
						id: 74130,
						name: 'Gorgeous Studio in Midtown Manhattan'
					}
				]));
			}
			return;
		}

		// 5. Mock POST /bookings (Beds24 API v2 Create or Update Bookings -> multiplePostResponse)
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

					if (bookings.length === 0 || (!bookings[0].roomId && !bookings[0].id)) {
						res.writeHead(400);
						res.end(JSON.stringify({ error: 'Missing roomId in booking payload' }));
						return;
					}

					// Validate official Beds24 API v2 fields strictly (reject hallucinated v1/invalid fields).
					for (const b of bookings) {
						if (!b.id && (!b.arrival || !b.departure)) {
							res.writeHead(400);
							res.end(JSON.stringify({ error: 'Beds24 API v2 requires arrival and departure dates' }));
							return;
						}
						if ('guestFirstName' in b || 'guestLastName' in b || 'guestEmail' in b || 'firstNight' in b) {
							res.writeHead(400);
							res.end(JSON.stringify({ error: 'Invalid non-v2 fields detected (use firstName, lastName, email, arrival, departure)' }));
							return;
						}
					}

					const results = bookings.map((b, index) => {
						const assignedId = b.id || (98765400 + index + 1);
						const record = {
							id: assignedId,
							roomId: b.roomId,
							status: b.status || 'confirmed',
							arrival: b.arrival,
							departure: b.departure,
							firstName: b.firstName,
							lastName: b.lastName,
							email: b.email,
							price: b.price,
							invoiceItems: b.invoiceItems || []
						};
						return {
							success: true,
							new: b.id ? {} : record,
							modified: b.id ? record : {},
							errors: [],
							warnings: []
						};
					});

					res.writeHead(201);
					res.end(JSON.stringify(results));
				} catch (err) {
					res.writeHead(400);
					res.end(JSON.stringify({ error: 'Malformed JSON payload' }));
				}
			});
			return;
		}

		// 6. Mock GET /bookings (Beds24 API v2 Bookings Pull)
		if (method === 'GET' && pathname === '/bookings') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				success: true,
				type: 'booking',
				pages: { nextPageExists: false, nextPageLink: null },
				data: [
					{
						id: 88765432,
						propertyId: 74130,
						roomId: 170328,
						status: 'confirmed',
						arrival: '2027-04-01',
						departure: '2027-04-04',
						numAdult: 2,
						numChild: 0,
						firstName: 'Alex',
						lastName: 'Smith',
						email: 'alex@example.com',
						price: 422.6,
						invoiceItems: [
							{ type: 'charge', qty: 1, amount: 422.6, lineTotal: 422.6, description: 'Stay' },
							{ type: 'payment', qty: null, amount: 422.6, lineTotal: -422.6, description: 'Channel Collect' }
						]
					}
				]
			}));
			return;
		}

		// 7. Mock GET & POST /channels/settings (Beds24 iCalImport settings)
		if (method === 'GET' && pathname === '/channels/settings') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			const propertyId = parseInt(parsedUrl.searchParams.get('propertyId') || '0', 10);
			const channel = parsedUrl.searchParams.get('channel') || '';
			if (!propertyId || channel !== 'iCalImport') {
				res.writeHead(400);
				res.end(JSON.stringify({ error: 'Missing propertyId or invalid channel' }));
				return;
			}

			res.writeHead(200);
			res.end(JSON.stringify({
				success: true,
				type: 'channelsSetting',
				data: [
					{
						channel: 'iCalImport',
						properties: [
							{
								id: propertyId,
								roomTypes: [
									{
										id: 170328,
										iCalUri1: 'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4',
										iCalUri2: 'https://whimstay-production-assets.s3.amazonaws.com/calendar/whimstay.ics',
										iCalUri3: '',
										ignoreContaining1: '',
										ignoreContaining2: '',
										ignoreContaining3: '',
										import1: 'endDateCheckout',
										import2: 'endDateCheckout',
										import3: 'disable'
									}
								]
							}
						]
					}
				]
			}));
			return;
		}

		if (method === 'POST' && pathname === '/channels/settings') {
			const accessToken = req.headers['token'] || '';
			if (!accessToken) {
				res.writeHead(401);
				res.end(JSON.stringify({ error: 'Unauthorized: Missing access token' }));
				return;
			}

			let bodyStr = '';
			req.on('data', chunk => { bodyStr += chunk.toString(); });
			req.on('end', () => {
				try {
					const body = JSON.parse(bodyStr || '[]');
					const items = Array.isArray(body) ? body : [body];
					if (items.length === 0 || items[0].channel !== 'iCalImport') {
						res.writeHead(400);
						res.end(JSON.stringify({ error: 'Invalid channel settings payload' }));
						return;
					}
					res.writeHead(201);
					res.end(JSON.stringify([{ success: true, modified: items[0], errors: [], warnings: [] }]));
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

test('GET /authentication/details - Returns granted booking/financial scopes', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/authentication/details`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.validToken, true);
	assert.ok(data.token.scopes.includes('all:bookings'));
	assert.ok(data.token.scopes.includes('all:bookings-personal'));
	assert.ok(data.token.scopes.includes('all:bookings-financial'));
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
// BIDIRECTIONAL RESERVATION & WEBHOOK SYNC TESTS (Official Beds24 API v2 Spec)
// =============================================================================

test('POST /bookings - Valid Beds24 API v2 booking with daily charges & payment returns 201 multiplePostResponse', async () => {
	const bookingPayload = [
		{
			roomId: 170328,
			status: 'confirmed',
			arrival: '2026-11-01',
			departure: '2026-11-04',
			numAdult: 2,
			numChild: 0,
			firstName: 'Jane',
			lastName: 'Doe',
			email: 'jane.doe@example.com',
			phone: '+1-555-0199',
			mobile: '+1-555-0199',
			apiReference: 'HOMEY-1042',
			refererEditable: 'reservationresources.com',
			price: 450.00,
			invoiceItems: [
				{ type: 'charge', description: 'Nightly Rate - 2026-11-01 (Sun)', amount: 150.00, qty: 1 },
				{ type: 'charge', description: 'Nightly Rate - 2026-11-02 (Mon)', amount: 150.00, qty: 1 },
				{ type: 'charge', description: 'Nightly Rate - 2026-11-03 (Tue)', amount: 150.00, qty: 1 },
				{ type: 'payment', description: 'Website Payment (Reservation #1042)', amount: 450.00 }
			],
			actions: { allowWebhooks: false }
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
	assert.equal(data[0].success, true);
	assert.ok(data[0].new.id > 0);
	assert.equal(data[0].new.firstName, 'Jane');
	assert.equal(data[0].new.invoiceItems.length, 4);
	assert.equal(data[0].new.invoiceItems[0].type, 'charge');
	assert.equal(data[0].new.invoiceItems[3].type, 'payment');
});

test('POST /bookings - Missing token returns HTTP 401 Unauthorized', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/bookings`, {
		method: 'POST',
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify([{ roomId: 170328, arrival: '2026-11-01', departure: '2026-11-03' }])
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
		body: JSON.stringify([{ firstName: 'No Room', arrival: '2026-11-01', departure: '2026-11-03' }])
	});

	assert.equal(res.status, 400);
	const data = await res.json();
	assert.ok(data.error.includes('Missing roomId'));
});

test('GET /bookings - Returns paginated Beds24 API v2 bookings list with invoiceItems', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/bookings?departureFrom=2027-01-01&includeInvoiceItems=true`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.success, true);
	assert.equal(data.data.length, 1);
	assert.equal(data.data[0].id, 88765432);
	assert.equal(data.data[0].invoiceItems[1].lineTotal, -422.6);
});

test('GET /channels/settings - Returns Beds24 iCalImport room slot configuration', async () => {
	const res = await fetch(`http://localhost:${MOCK_PORT}/channels/settings?propertyId=74130&channel=iCalImport`, {
		headers: { 'token': 'mock_access_token_abc123' }
	});

	assert.equal(res.status, 200);
	const data = await res.json();
	assert.equal(data.success, true);
	const rt = data.data[0].properties[0].roomTypes[0];
	assert.equal(rt.id, 170328);
	assert.equal(rt.import1, 'endDateCheckout');
	assert.equal(rt.import2, 'endDateCheckout');
});

test('POST /channels/settings - Disables and restores specific Homey iCalImport slot without altering slot 2', async () => {
	const disablePayload = [
		{
			channel: 'iCalImport',
			properties: [{ id: 74130, roomTypes: [{ id: 170328, import1: 'disable' }] }]
		}
	];

	const resDisable = await fetch(`http://localhost:${MOCK_PORT}/channels/settings`, {
		method: 'POST',
		headers: { 'token': 'mock_access_token_abc123', 'Content-Type': 'application/json' },
		body: JSON.stringify(disablePayload)
	});
	assert.equal(resDisable.status, 201);
	const dData = await resDisable.json();
	assert.equal(dData[0].success, true);
	assert.equal(dData[0].modified.properties[0].roomTypes[0].import1, 'disable');
	assert.equal(dData[0].modified.properties[0].roomTypes[0].import2, undefined);

	const restorePayload = [
		{
			channel: 'iCalImport',
			properties: [{
				id: 74130,
				roomTypes: [{
					id: 170328,
					iCalUri1: 'https://reservationresources.com/ical/?iCal=1e9212dcc647116a4516f1f1ccf9d7a4',
					ignoreContaining1: '',
					import1: 'endDateCheckout'
				}]
			}]
		}
	];
	const resRestore = await fetch(`http://localhost:${MOCK_PORT}/channels/settings`, {
		method: 'POST',
		headers: { 'token': 'mock_access_token_abc123', 'Content-Type': 'application/json' },
		body: JSON.stringify(restorePayload)
	});
	assert.equal(resRestore.status, 201);
	const rData = await resRestore.json();
	assert.equal(rData[0].success, true);
	assert.equal(rData[0].modified.properties[0].roomTypes[0].import1, 'endDateCheckout');
});

test('PHP Unit & Integration Suite - Homey_Channel_Sync_Reservations & Beds24 API v2 Adapter', () => {
	const phpTestPath = path.resolve(process.cwd(), 'tests/unit/reservations-sync.test.php');
	const output = execFileSync('php', [phpTestPath], { encoding: 'utf8' });
	assert.ok(output.includes('0 failed'), `Expected 0 PHP test failures, got:\n${output}`);
});
