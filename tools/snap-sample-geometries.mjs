/*
 * One-off development helper: align the sample landmarks to the nearest OSM
 * road, then rebuild each route geometry from the direction's ordered stops
 * through OSRM.
 *
 * This makes the drawn line follow real roads and removes the detours produced
 * by joining every hand-placed point separately. The map marker and the line
 * endpoint then describe the same curb-side stop.
 *
 * The result is still SAMPLE DATA. It is not a field-verified TOMECO path;
 * TOMECO personnel must review it on the map editor before publication.
 *
 * Usage:
 *   node tools/snap-sample-geometries.mjs
 */
import { readFileSync, writeFileSync } from 'node:fs';

const dataDir = new URL('../data/', import.meta.url);
const geometriesFile = new URL('route_geometries.json', dataDir);
const variantsFile = new URL('route_variants.json', dataDir);
const reroutesFile = new URL('temporary_reroutes.json', dataDir);
const landmarksFile = new URL('landmarks.json', dataDir);
const service = 'https://router.project-osrm.org';
const snapLandmarks = process.argv.includes('--snap-landmarks');

const geometriesDocument = JSON.parse(readFileSync(geometriesFile, 'utf8'));
const variants = JSON.parse(readFileSync(variantsFile, 'utf8')).variants || [];
const reroutes = JSON.parse(readFileSync(reroutesFile, 'utf8')).reroutes || [];
const landmarksDocument = JSON.parse(readFileSync(landmarksFile, 'utf8'));
const landmarks = landmarksDocument.landmarks || [];

const landmarkById = Object.fromEntries(landmarks.map((landmark) => [landmark.id, landmark]));

// First direction that uses each geometry decides its stop order.
const stopsByGeometry = {};

for (const variant of variants) {
    if (variant.geometry_id && !stopsByGeometry[variant.geometry_id] && (variant.stops || []).length >= 2) {
        stopsByGeometry[variant.geometry_id] = variant.stops;
    }
}

for (const reroute of reroutes) {
    if (reroute.geometry_id && !stopsByGeometry[reroute.geometry_id] && (reroute.stops || []).length >= 2) {
        stopsByGeometry[reroute.geometry_id] = reroute.stops;
    }
}

async function fetchJson(url) {
    const response = await fetch(url, {
        headers: { 'Accept': 'application/json', 'User-Agent': 'SakayTacloban-prototype/1.0' },
    });

    if (!response.ok) {
        throw new Error(`HTTP ${response.status} for ${url}`);
    }

    return response.json();
}

async function snapToRoad(landmark) {
    const url = `${service}/nearest/v1/driving/${landmark.lng},${landmark.lat}?number=1`;
    const data = await fetchJson(url);

    if (data.code !== 'Ok' || !data.waypoints || !data.waypoints.length) {
        throw new Error(`nearest failed with code ${data.code}`);
    }

    return data.waypoints[0];
}

if (snapLandmarks) {
    let moved = 0;

    for (const landmark of landmarks) {
        try {
            const nearest = await snapToRoad(landmark);
            const [lng, lat] = nearest.location;
            const offset = Number(nearest.distance || 0);

            landmark.lng = Number(lng.toFixed(6));
            landmark.lat = Number(lat.toFixed(6));
            moved++;
            console.log(`${landmark.id}: moved ${Math.round(offset)} m to the nearest road`);
        } catch (error) {
            console.warn(`${landmark.id}: ${error.message}; keeping stored coordinates.`);
        }

        await new Promise((resolve) => setTimeout(resolve, 350));
    }

    landmarksDocument._meta = {
        ...(landmarksDocument._meta || {}),
        note: 'Sample landmark coordinates snapped to the nearest OpenStreetMap road so the map marker and route line agree. Names refer to real places; the curb-side position still requires field verification.',
        updated: new Date().toISOString().slice(0, 10),
    };

    writeFileSync(landmarksFile, JSON.stringify(landmarksDocument, null, 2) + '\n');
    console.log(`Snapped ${moved} of ${landmarks.length} landmarks.`);
}

async function routeThrough(stopIds) {
    const points = stopIds
        .map((id) => landmarkById[id])
        .filter(Boolean)
        .map((landmark) => `${landmark.lng},${landmark.lat}`);

    if (points.length < 2) {
        throw new Error('not enough known landmarks');
    }

    const url = `${service}/route/v1/driving/${points.join(';')}`
        + '?geometries=geojson&overview=full&continue_straight=false';

    const data = await fetchJson(url);

    if (data.code !== 'Ok' || !data.routes || !data.routes.length) {
        throw new Error(`route failed with code ${data.code}`);
    }

    return data.routes[0].geometry.coordinates;
}

let changed = 0;

for (const geometry of geometriesDocument.geometries || []) {
    const stopIds = stopsByGeometry[geometry.id];

    if (!stopIds) {
        console.warn(`${geometry.id}: no direction stop order found, keeping stored coordinates.`);
        continue;
    }

    try {
        const coordinates = await routeThrough(stopIds);

        if (coordinates.length < 2) {
            throw new Error('empty geometry');
        }

        geometry.coordinates = coordinates.map(([lng, lat]) => [
            Number(lng.toFixed(6)),
            Number(lat.toFixed(6)),
        ]);
        geometry.label = `${geometry.label || 'SAMPLE GEOMETRY'} – follows OSM roads`;
        changed++;
        console.log(`${geometry.id}: ${stopIds.join(' → ')} (${geometry.coordinates.length} points)`);
    } catch (error) {
        console.warn(`${geometry.id}: ${error.message}; keeping stored coordinates.`);
    }

    await new Promise((resolve) => setTimeout(resolve, 350));
}

geometriesDocument._meta = {
    ...(geometriesDocument._meta || {}),
    note: 'Sample geometry rebuilt from each direction\'s ordered stops with OSRM and OpenStreetMap roads. It still does not represent a field-verified official jeepney or multicab path; TOMECO personnel must review it on the map editor before publication.',
    updated: new Date().toISOString().slice(0, 10),
};

writeFileSync(geometriesFile, JSON.stringify(geometriesDocument, null, 2) + '\n');
console.log(`Rebuilt ${changed} of ${(geometriesDocument.geometries || []).length} geometries.`);
