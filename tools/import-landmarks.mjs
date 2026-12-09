/*
 * Import extra Tacloban landmarks from a geocoding service.
 *
 * The API key is read from .env or the environment; it is never written into
 * data/ or printed. Results are still SAMPLE DATA: a geocoder finds a place,
 * not the exact curb-side waiting spot, so TOMECO must verify every one.
 *
 * Candidates come from tools/landmark-candidates.txt (one place per line, #
 * starts a comment). Names the provider cannot find inside Tacloban are skipped.
 * After this runs, snap the new points to the nearest road with:
 *   node tools/snap-sample-geometries.mjs --snap-landmarks
 *
 * Usage:
 *   node tools/import-landmarks.mjs --provider=maptiler --limit=100
 *   node tools/import-landmarks.mjs --provider=nominatim --limit=5 --dry-run
 *
 * Keys: MAPTILER_KEY, GEOAPIFY_KEY, LOCATIONIQ_KEY, OPENCAGE_KEY.
 * Nominatim needs no key but a contact address in GEOCODER_CONTACT.
 */
import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';

const dataDir = new URL('../data/', import.meta.url);
const landmarksFile = new URL('landmarks.json', dataDir);
const candidatesFile = new URL('landmark-candidates.txt', import.meta.url);

// Tacloban City core (airport to Abucay to downtown to Sagkahan), used both to
// bias the search and to reject results that land in a neighbouring town.
const CITY_BBOX = [124.96, 11.20, 125.06, 11.28];
const CITY_VIEWBOX = '124.96,11.28,125.06,11.20';
const DUPLICATE_METRES = 40;

function argument(name, fallback) {
    const prefix = '--' + name + '=';
    const found = process.argv.find((value) => value.startsWith(prefix));

    return found ? found.slice(prefix.length) : fallback;
}

function readDotEnv() {
    const values = {};

    try {
        const raw = readFileSync(new URL('../.env', import.meta.url), 'utf8');

        for (const line of raw.split(/\r?\n/)) {
            const match = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/);

            if (!match) {
                continue;
            }

            values[match[1]] = match[2].trim().replace(/^["']|["']$/g, '');
        }
    } catch (error) {
        // No .env is fine; the shell can provide the variables instead.
    }

    return values;
}

const dotEnv = readDotEnv();
const env = (name) => process.env[name] || dotEnv[name] || '';

const providerName = argument('provider', env('GEOCODER_PROVIDER') || '');
const limit = Number(argument('limit', '100'));
const dryRun = process.argv.includes('--dry-run');

async function fetchJson(url) {
    const response = await fetch(url, {
        headers: {
            'Accept': 'application/json',
            'User-Agent': 'SakayTacloban-prototype/1.0'
                + (env('GEOCODER_CONTACT') ? ' (' + env('GEOCODER_CONTACT') + ')' : ''),
        },
    });

    if (!response.ok) {
        throw new Error('HTTP ' + response.status + ' ' + (await response.text()).slice(0, 200));
    }

    return response.json();
}

function withinCity(lat, lng) {
    return lat >= CITY_BBOX[1] && lat <= CITY_BBOX[3]
        && lng >= CITY_BBOX[0] && lng <= CITY_BBOX[2];
}

const PROVIDERS = {
    maptiler: {
        keyEnv: 'MAPTILER_KEY',
        delayMs: 300,
        async search(query, key) {
            const url = 'https://api.maptiler.com/geocoding/' + encodeURIComponent(query) + '.json'
                + '?key=' + encodeURIComponent(key)
                + '&country=ph&bbox=' + CITY_BBOX.join(',') + '&limit=1&language=en';
            const data = await fetchJson(url);
            const feature = (data.features || [])[0];

            if (!feature) {
                return null;
            }

            const [lng, lat] = feature.geometry.coordinates;
            const context = Object.fromEntries(
                (feature.context || []).map((part) => [String(part.id).split('.')[0], part.text])
            );

            return {
                lat,
                lng,
                label: feature.place_name || feature.text || query,
                barangay: context.suburb || context.locality || context.neighbourhood || '',
            };
        },
    },
    geoapify: {
        keyEnv: 'GEOAPIFY_KEY',
        delayMs: 250,
        async search(query, key) {
            const url = 'https://api.geoapify.com/v1/geocode/search'
                + '?text=' + encodeURIComponent(query)
                + '&filter=rect:' + CITY_BBOX.join(',')
                + '&limit=1&lang=en&apiKey=' + encodeURIComponent(key);
            const data = await fetchJson(url);
            const feature = (data.features || [])[0];

            if (!feature || !feature.properties) {
                return null;
            }

            const properties = feature.properties;

            return {
                lat: Number(properties.lat),
                lng: Number(properties.lon),
                label: properties.formatted || properties.name || query,
                barangay: properties.suburb || properties.district || properties.city || '',
            };
        },
    },
    locationiq: {
        keyEnv: 'LOCATIONIQ_KEY',
        delayMs: 1000,
        async search(query, key) {
            const url = 'https://us1.locationiq.com/v1/search'
                + '?key=' + encodeURIComponent(key)
                + '&q=' + encodeURIComponent(query)
                + '&format=jsonv2&countrycodes=ph&limit=1&addressdetails=1'
                + '&bounded=1&viewbox=' + CITY_VIEWBOX;
            const data = await fetchJson(url);
            const result = Array.isArray(data) ? data[0] : null;

            if (!result) {
                return null;
            }

            const address = result.address || {};

            return {
                lat: Number(result.lat),
                lng: Number(result.lon),
                label: result.display_name || query,
                barangay: address.suburb || address.neighbourhood || address.city_district || '',
            };
        },
    },
    opencage: {
        keyEnv: 'OPENCAGE_KEY',
        delayMs: 1000,
        async search(query, key) {
            const url = 'https://api.opencagedata.com/geocode/v1/json'
                + '?q=' + encodeURIComponent(query)
                + '&key=' + encodeURIComponent(key)
                + '&countrycode=ph&limit=1'
                + '&bounds=' + CITY_BBOX.join(',');
            const data = await fetchJson(url);
            const result = (data.results || [])[0];

            if (!result) {
                return null;
            }

            const components = result.components || {};

            return {
                lat: result.geometry.lat,
                lng: result.geometry.lng,
                label: result.formatted || query,
                barangay: components.suburb || components.neighbourhood || components.city_district || '',
            };
        },
    },
    nominatim: {
        keyEnv: null,
        delayMs: 1100,
        async search(query) {
            const url = 'https://nominatim.openstreetmap.org/search'
                + '?q=' + encodeURIComponent(query)
                + '&format=jsonv2&countrycodes=ph&limit=1&addressdetails=1'
                + '&bounded=1&viewbox=' + CITY_VIEWBOX;
            const data = await fetchJson(url);
            const result = Array.isArray(data) ? data[0] : null;

            if (!result) {
                return null;
            }

            const address = result.address || {};

            return {
                lat: Number(result.lat),
                lng: Number(result.lon),
                label: result.display_name || query,
                barangay: address.suburb || address.neighbourhood || address.city_district || '',
            };
        },
    },
};

function normalise(value) {
    return String(value || '')
        .toLowerCase()
        .replace(/[^a-z0-9 ]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();
}

function slug(value) {
    return normalise(value)
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 60) || 'landmark';
}

function metresBetween(latA, lngA, latB, lngB) {
    const toRad = Math.PI / 180;
    const dLat = (latB - latA) * toRad;
    const dLng = (lngB - lngA) * toRad;
    const a = Math.sin(dLat / 2) ** 2
        + Math.cos(latA * toRad) * Math.cos(latB * toRad) * Math.sin(dLng / 2) ** 2;

    return 2 * 6371000 * Math.asin(Math.min(1, Math.sqrt(a)));
}

const provider = PROVIDERS[providerName];

if (!provider) {
    console.error('Choose a provider: ' + Object.keys(PROVIDERS).join(', ') + '.');
    process.exit(1);
}

const key = provider.keyEnv ? env(provider.keyEnv) : '';

if (provider.keyEnv && !key) {
    console.error('Set ' + provider.keyEnv + ' in .env or the environment.');
    process.exit(1);
}

const document = JSON.parse(readFileSync(landmarksFile, 'utf8'));
const landmarks = document.landmarks || [];
const existingNames = new Set(landmarks.map((landmark) => normalise(landmark.name)));
const existingIds = new Set(landmarks.map((landmark) => landmark.id));

const candidates = readFileSync(candidatesFile, 'utf8')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter((line) => line !== '' && !line.startsWith('#'));

const added = [];

for (const name of candidates) {
    if (added.length >= limit) {
        break;
    }

    const normalised = normalise(name);

    if (existingNames.has(normalised)) {
        continue;
    }

    let place = null;

    try {
        place = await provider.search(name, key);
    } catch (error) {
        console.warn('skip ' + name + ': ' + error.message);
        await new Promise((resolve) => setTimeout(resolve, provider.delayMs));
        continue;
    }

    if (!place) {
        console.warn('skip ' + name + ': not found in Tacloban');
        await new Promise((resolve) => setTimeout(resolve, provider.delayMs));
        continue;
    }

    const lat = Number(place.lat);
    const lng = Number(place.lng);

    if (!Number.isFinite(lat) || !Number.isFinite(lng) || !withinCity(lat, lng)) {
        console.warn('skip ' + name + ': result outside the Tacloban bounding box');
        await new Promise((resolve) => setTimeout(resolve, provider.delayMs));
        continue;
    }

    const nearest = landmarks
        .concat(added)
        .find((landmark) => metresBetween(lat, lng, landmark.lat, landmark.lng) < DUPLICATE_METRES);

    if (nearest) {
        console.log('skip ' + name + ': within ' + DUPLICATE_METRES + ' m of ' + nearest.name);
        await new Promise((resolve) => setTimeout(resolve, provider.delayMs));
        continue;
    }

    let id = slug(name);
    let suffix = 2;

    while (existingIds.has(id)) {
        id = slug(name) + '-' + suffix;
        suffix++;
    }

    existingIds.add(id);
    existingNames.add(normalised);

    // Numbered barangays often come back with no suburb; the name itself says
    // which barangay it is, so use that rather than leaving the field blank.
    const barangayMatch = name.match(/^Barangay (\d+)/);

    const landmark = {
        id,
        name,
        barangay: place.barangay || (barangayMatch ? 'Barangay ' + barangayMatch[1] : ''),
        lat: Number(lat.toFixed(6)),
        lng: Number(lng.toFixed(6)),
        aliases: [normalised],
    };

    landmarks.push(landmark);
    added.push(landmark);
    console.log('+ ' + landmark.name + ' (' + landmark.lat + ', ' + landmark.lng + ') as ' + landmark.id);

    await new Promise((resolve) => setTimeout(resolve, provider.delayMs));
}

if (added.length === 0) {
    console.log('Nothing new to add.');
    process.exit(0);
}

document.landmarks = landmarks;
document._meta = {
    ...(document._meta || {}),
    note: 'Sample landmark coordinates: names refer to real places, positions come from '
        + providerName + ' geocoding and are snapped to the nearest OpenStreetMap road. '
        + 'The curb-side position still requires field verification.',
    updated: new Date().toISOString().slice(0, 10),
};

if (dryRun) {
    console.log('Dry run: would add ' + added.length + ' landmarks.');
} else {
    const backupDir = new URL('backups/', dataDir);
    mkdirSync(backupDir, { recursive: true });

    const stamp = new Date().toISOString().replace(/[:.]/g, '-');
    copyFileSync(landmarksFile, new URL('landmarks-' + stamp + '.json', backupDir));

    writeFileSync(landmarksFile, JSON.stringify(document, null, 2) + '\n');
    console.log('Added ' + added.length + ' landmarks. Now run:');
    console.log('  node tools/snap-sample-geometries.mjs --snap-landmarks');
}
