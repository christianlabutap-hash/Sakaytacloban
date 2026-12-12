# SakayTacloban

Commuter route information system for jeepneys and multicabs in Tacloban City, plus a
TOMECO route-maintenance dashboard.

> **Prototype data notice.** Every route, stop, schedule, transfer point, restriction and
> fare shipped with this build is **SAMPLE DATA – NOT OFFICIAL TRANSPORTATION INFORMATION**.
> Replace it with verified TOMECO / LTFRB Regional Office VIII records before showing the
> system to commuters. The labels are stored in each `data/*.json` `_meta` block and shown
> in the interface.

---

## 1. What this repository actually contains

The project folder was empty when work started (no `composer.json`, no `artisan`, no
existing Laravel app, no route data), so a **fresh Laravel 12.75 application** was
scaffolded here and the SakayTacloban features were built on top of it.

Technology: PHP 8.2+, Laravel 12, Blade, plain CSS and vanilla JavaScript, Leaflet 1.9.4
with OpenStreetMap tiles in light mode and Esri's World Dark Gray Canvas in dark mode,
Leaflet-Geoman for map editing, JSON files for transportation data. No React/Vue/Angular, no frontend build step.

## 2. Running it

### What you need

- **PHP 8.2 or newer** with the `pdo_sqlite`, `mbstring`, `openssl`, `fileinfo` and `curl`
extensions enabled (XAMPP, Laragon, Herd, `php` from your OS package manager, etc.).
- **Composer 2** — <https://getcomposer.org/download/>.
- **Node.js is not required.** The CSS and JavaScript are served straight from `public/`;
the Vite files are unused skeleton leftovers.

`vendor/`, `.env` and `database/database.sqlite` are intentionally **not** committed, so a
fresh clone has to install and initialise them once.

### First-time setup (fresh clone)

Run these from the project root:

```bash
composer install
cp .env.example .env        # Windows PowerShell: Copy-Item .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

The equivalent one-liner is `composer setup`; it does everything except `php artisan serve`.

Then open:

| URL | Purpose |
| --- | --- |
| `http://127.0.0.1:8000/` | Landing page (no account needed) |
| `http://127.0.0.1:8000/routes` | Route directory (browse published routes) |
| `http://127.0.0.1:8000/routes/J01` | One route: stops, schedules, fare reference and map |
| `http://127.0.0.1:8000/plan` | Journey planner and map |
| `http://127.0.0.1:8000/admin/login` | TOMECO dashboard sign-in |

`php artisan serve` prints the address it is listening on (usually port 8000; pass
`--port=8001` if that port is taken). Administrative accounts live in the default SQLite
database and are created by the seeder — see section 4 for the credentials.

### Every later run

```bash
php artisan serve
```

If dependencies or database changes are pulled in, rerun `composer install` and
`php artisan migrate --seed`.

### When it will not start

| Message | Fix |
| --- | --- |
| `Failed opening required .../vendor/autoload.php` | `composer install` |
| `No application encryption key has been specified` | `php artisan key:generate` |
| `Database file at path ... does not exist` or `no such table: sessions` | `php artisan migrate --seed` |
| `could not find driver` (SQLite) | Enable `pdo_sqlite` in `php.ini` and restart the terminal |
| `'php' is not recognized` / `command not found` | Add PHP to `PATH`, or call the full path to `php` |
| `composer: command not found` | Install Composer 2 and reopen the terminal |

If the app starts but a page returns a 500, check `storage/logs/laravel.log`; the last
error usually names the missing step. `storage/` and `bootstrap/cache/` must stay writable
by the user running PHP (the committed `.gitignore` files keep the folders in Git).

## 3. Landing page photograph

Place your own photograph at:

```
public/images/tacloban-hero.jpg
```

The page references that exact path with CSS `background-image`, `background-size: cover`,
`background-position: center`, and a dark overlay for text contrast. The image is never
stretched. Until the file exists, a temporary dark-green gradient is shown with a small
note naming the required path — no stock or AI-generated image is substituted. See
`public/images/README.txt`.

`public/images/social-preview.png` is the 1200×630 Open Graph/Twitter card linked from
the public layouts. Regenerate it when the brand type, hero photo or route list changes.

## 4. TOMECO accounts

Accounts live in the `users` table with **bcrypt hashes** and a `role` column. Sign-in uses
Laravel's standard web guard, and `AdminUserSeeder` creates these starter accounts:

| Role | Email | Password |
| --- | --- | --- |
| System administrator | `admin@tomeco.local` | `SakayTacloban#2026` |
| TOMECO route editor | `editor@tomeco.local` | `Editor#2026` |
| TOMECO publisher | `publisher@tomeco.local` | `Publisher#2026` |

Change these before any real use. Editors can create/edit routes, add directions, draw
geometry and manage stops/schedules/restrictions/reroutes, but their variants can only be
saved as `draft` or `for_review`. Only administrators and publishers can mark a variant or
a route `verified`/`published`/`archived`. Manage accounts and roles in the `users` table;
the guard drops access automatically when an account is deleted.

## 4a. Mapping a specific vehicle's route

Admin → **Map routes** (`/admin/map`) is the entry point for drawing paths per vehicle type.
Filter by **Jeepneys** or **Multicabs**, then open a route's map editor.

1. Route master record (`/admin/routes`) — vehicle type, origin, destination.
2. Schedule window (`/admin/schedules`) — required, because every direction variant belongs
   to one operating window.
3. **Add a direction** in the map editor — creates the outbound or return variant for that
   schedule. The editor no longer dead-ends on a route that has no variant yet.
4. Draw the path by clicking along the actual roads, drag points to adjust, undo, and save.
   Manual drawing is always available; OSRM snapping is optional. Every mapped landmark is
   shown as a dot on the editor map — click one to add or remove it from the stop order.
5. Build the **stop order** by adding landmarks and dragging them into the order the vehicle
   travels (arrow buttons do the same for keyboard users). The saved order is what the
   planner uses: travel is only allowed from an earlier stop to a later one, and the order
   drives boarding/drop-off instructions. Removing every stop is saved as an empty list.
   Set the **variant status** on the same form.
6. The stop order is the boarding and drop-off reference. Landmarks are the single place
   register, so there is no separate point-placement step: a commuter can board or alight
   at any landmark in the direction's stop order, or anywhere along the saved path.
7. Repeat for the return direction. It is never mirrored automatically. To save time, use
   **Create reverse direction** on an existing direction: it copies the stored path and stop
   order into the opposite direction on the **same schedule window**, reverses both the path
   and the stop order, and gets its own geometry record. Review one-way roads and any
   one-way loading area before publishing. **Duplicate** still copies without reversing
   when the two directions are not simple opposites.
8. A publisher verifies and publishes the route.

## 4b. Boarding anywhere along the route

Landmark Management is the single register for loading and unloading areas; there is no
separate Points page. The drawn route path is still the reference: the planner projects the
commuter's points onto each active path and picks a boarding and drop-off position on the
road. The nearest registered landmark that can be reached within the walking limit is used
when there is one; otherwise the exact road position is used, and a legacy curbside record
is used for its name when one exists. Every walk in a journey — start to boarding point,
between two connecting routes, and drop-off to destination — must be **500 m or less**
(`sakay.walking.max_metres`). A journey with a longer walk is never shown; the planner
checks the next-best combination instead. When an OSRM server is configured the distance is
the measured pedestrian route (`SAKAY_WALK_OSRM_PROFILE`, default `foot`); without one it is
a conservative estimate (straight line × `SAKAY_WALK_DETOUR_FACTOR`, default 1.35) and the
instructions say so explicitly.

Every stop ahead of the boarding point is compared as a possible drop-off. The planner
weighs the vehicle distance to that stop against the measured walk to the destination, so a
loop passenger gets off early when that is faster and cheaper than riding the whole loop.
A stop behind the boarding point on a loop is used only when no earlier valid drop-off
exists, and the drawn leg and fare then follow the distance actually travelled. The
destination may be on the opposite kerb: a drop-off landmark on the correct kerb is used
when the walk from it is within the limit, and an unverified crossing is never assumed.

Route restrictions, schedules and temporary reroutes still apply. Only published routes
with an active schedule and a drawn path are used, and no stop, route or availability is
invented when the stored data has none.

A variant is offered to commuters only when all of the following are true: the variant and
its route are `published`/`verified`, its schedule is active at the current Asia/Manila
time and inside its effective dates, no verified restriction blocks it, **and it has a saved
road path of at least two points**. An unmapped or draft variant is never shown.

## 5. How the system is organised

### Commuter flow

```
/routes  ──►  published routes only (browse, search, vehicle filter)
/routes/{code}  ──►  directions, stop order, operating windows, fare reference, map

/plan  ──►  POST /api/journeys  ──►  RouteMatcher
                                     ├── RouteScheduleService  (time/day/dates/restrictions/reroutes)
                                     ├── RouteGeometryService  (stored GeoJSON, leg distance)
                                     ├── FareCalculator        (stored fare references)
                                     └── JourneyInstructionService
```

- Direct journeys are always preferred. If one exists, **only** direct journeys are
  returned: A → B, exactly two markers, no transfer.
- If not, connecting routes are searched outward from every route serving the starting
  point, up to `sakay.planner.max_transfers` (default two, capped at four). A two-route
  trip has markers A → B → C; a three-route trip adds another transfer and marker. Routes
  already used are never repeated, and a journey stops as soon as a route reaches the
  destination.
- A transfer uses a recorded transfer landmark when both routes serve it. Otherwise the
  connecting walk must be within the same 500 m limit, so two nearby roads are not joined
  unless the commuter can actually walk between them. A journey whose walking segment is
  longer is rejected and another combination is searched.
- Travel always follows the stored geometry direction. On an open route a point behind
  the boarding spot is rejected; on a closed loop it is reached by finishing the loop, and
  the wrapped path, distance and fare are used instead of a geographic shortcut.
- Variants must be published/verified, inside their schedule window for the current
  **Asia/Manila** time, inside their effective dates, and not blocked by an active
  verified restriction.
- Approved temporary reroutes replace geometry/stops only inside their start/end period.
- A pinned spot (GPS or a map tap) is not a landmark. It is projected onto every active
  route path; a recorded stop near the projection is preferred, otherwise the exact road
  position is used. The planner adds a walking step to that position. Both ends can be
  pinned, and a pin farther than the configured walk limit from every active path is
  rejected with a friendly message.
- `/routes` lists only `published`/`verified` routes. Each card shows the vehicle type, corridor, operating windows and stop names. Search matches the route code, name, description and stop names, and the vehicle filter separates jeepneys from multicabs. A route with any variant available at the current Asia/Manila time is marked **In service now**. Status is evaluated once per request and shown with its timestamp.
- `/routes/{code}` opens one published route: every visible direction window with its day/time range and effective dates, the ordered stop list the planner uses, the stored fare reference (base fare, base distance and per-kilometre rate) and a Leaflet map. The map draws one direction at a time from the stored GeoJSON path and numbers the stops in travel order; no path is invented. Draft routes and draft variants are never listed or rendered.
- Every plan also carries commuter notices: a rush-hour message when the search falls in a
  configured weekday peak window, and a **road change** message when a verified one-way
  restriction is active on a road used by this trip. Notices are sample advisories, not
  official TOMECO or LTFRB alerts.
- The map draws each walk as a dashed line. When a pedestrian route was measured the line
  follows that footpath; otherwise it is the direct line between the two points and the
  tooltip and instructions label it as an estimate. No walking path is invented.
- After a search the address bar carries the trip: landmark ids, or `origin_lat`/`origin_lng`
  and `destination_lat`/`destination_lng` for pinned ends. Reopening or sharing that URL
  restores the pins and plans the same trip; a landmark-only trip keeps the plain ids.

### Journey request, step by step

1. **Page.** `GET /plan` → `PlannerController@index()` loads landmarks, fare categories
   and the current Asia/Manila time, then renders `planner.blade.php`. `public/js/app.js`
   wires the form, resolves typed names to landmark ids (`destination-search.js`) and asks
   for GPS only when the commuter presses the location button (`location.js`).
2. **Request.** The form posts JSON to `POST /api/journeys` with landmark ids or
   `origin_lat`/`origin_lng` + `destination_lat`/`destination_lng`, a fare category and an
   optional `at`. `PlannerController@journeys()` validates required-without pairs, city
   bounds and the category, and ignores `at` unless `sakay.allow_time_override` is on.
3. **Match.** `RouteMatcher::plan()` takes over: `RouteScheduleService::now()` fixes the
   clock, `TransportationDataProvider` resolves the landmarks, and `prepareVariants()`
   keeps only variants that `variantIsAvailable()` accepts — published route and variant,
   a drawn path, an active schedule, and no blocking restriction. Active reroute stops are
   used instead of the variant's own stops.
4. **Pins.** If an end has no landmark, the matcher projects it onto each active route path.
   A nearby recorded stop is preferred, otherwise the road position itself becomes the
   boarding or drop-off point, provided it is inside the configured walk limit.
5. **Search.** Direct variants whose direction reaches the destination are built first;
   only when none exist does the matcher extend the journey through connecting routes. On
   a loop, a destination behind the boarding point is reached by continuing around the
   route. Each leg crops the stored geometry (`RouteGeometryService`, including an active
   reroute), is priced by `FareCalculator::calculate()` from the distance actually ridden,
   and gains its boarding/drop-off points.
6. **Finish.** `finalise()` adds step-by-step text (`JourneyInstructionService::build()`),
   leg count and total minutes. `result()` returns the context, up to five journeys, any
   rush-hour/one-way advisories and the sample-data label. Planning writes nothing to `data/`.
7. **Render.** `app.js#handleResults()` passes the payload to `Sakay.RouteResults`
   (cards and detail), `Sakay.MapView` (stored paths, A/B/C markers, dashed walk hints) and
   `Sakay.Fare`, then mirrors the trip into the URL so it can be shared or reopened.

### Backend files

| Path | Role |
| --- | --- |
| `app/Services/TransportationDataProvider.php` | Only gateway to `data/*.json`; locked writes, JSON validation, backups, activity log |
| `app/Services/RouteScheduleService.php` | Time/day/date/schedule/restriction/reroute resolution |
| `app/Services/RouteGeometryService.php` | GeoJSON LineString parsing, leg slicing, haversine distance |
| `app/Services/RouteMatcher.php` | A→B and A→B→C matching and rejection rules |
| `app/Services/FareCalculator.php` | Distance-based fare from stored references; verified-discount-only policy |
| `app/Services/JourneyInstructionService.php` | Step-by-step directions |
| `app/Services/RoadSnappingService.php` | Optional OSRM snapping; reports unavailability and never blocks manual drawing |
| `app/Models/User.php` | TOMECO account model and role helpers |
| `database/seeders/AdminUserSeeder.php` | Starter administrator/editor/publisher accounts |
| `app/Http/Middleware/AuthenticateAdmin.php` | Laravel auth guard for `/admin` |
| `app/Http/Middleware/EnsureAdminRole.php` | Role gate for publishing |
| `app/Http/Controllers/LandingController.php` | Landing page, hero-image detection |
| `app/Http/Controllers/PlannerController.php` | Planner page, landmark API, journey API |
| `app/Http/Controllers/PublicRouteController.php` | Public route directory (`/routes`, `/routes/{code}`) |
| `app/Http/Controllers/Admin/AdminMapController.php` | Vehicle-type route mapping overview (`/admin/map`) |
| `app/Http/Controllers/Admin/AdminMapEditorController.php` | Direction creation, geometry drawing/saving, optional snapping |
| `app/Http/Controllers/Admin/*` | Dashboard, routes, landmarks, stops, fares, schedules, restrictions, reroutes, history, data |

### Frontend files

```
public/css/app.css, landing.css, planner.css, routes.css, admin.css
public/js/location.js            GPS requested only on button press
public/js/map.js                 Leaflet map, layer groups, legend toggles, markers
public/js/map-theme.js           Theme-aware base tiles (OSM light / Esri dark)
public/js/destination-search.js  Landmark datalist + id resolution
public/js/route-results.js       Result cards and A→B / A→B→C detail rendering
public/js/fare-display.js        Fare formatting and sample labelling
public/js/journey-instructions.js Step list
public/js/app.js                 Planner orchestration
public/js/route-directory-map.js  Route detail map: one direction at a time, numbered stops
public/js/admin-route-editor.js  Manual drawing, vertex editing, undo, optional snapping
```

### Phones, tablets and desktop

The same pages serve desktop and touch devices; there is no separate mobile app.

- **Commuter planner.** Up to 720px the map is shown first, the legend starts
  collapsed (open it from its *Map legend* summary) and sits above the attribution
  line, and tapping a journey scrolls its detail into view. Map controls, legend
  checkboxes and summary rows keep ~40px touch targets, and the zoom buttons grow
  to 40px on touch devices. Either end of a trip can be pinned on the map.
- **TOMECO dashboard.** Up to 900px the sections move behind a **Menu** button that
  opens one scrollable row and closes on a link tap, Escape or an outside click.
  Up to 700px tables become labelled cards, so no admin table needs sideways scrolling.
  The map editor shows the map before its control column on small screens, with every
  landmark as a clickable dot and the route's stops numbered on the map.
- **Forms.** Phone browsers get 16px form text so they do not zoom when a field is
  focused, and buttons keep a 42–46px touch target. In admin cards, paired date/time
  fields wrap instead of pushing past the card edge, and the map editor's stop-order
  arrows are 36px square.
- The layouts are CSS breakpoints plus a few lines of JavaScript. Check them on a
  real phone before field use; they have not been tested on physical devices here.

### Data files (outside `public/`)

```
data/routes.json               route master records + verification status
data/route_variants.json       direction + schedule + geometry + ordered stops
data/route_schedules.json      time windows, days, effective dates
data/route_geometries.json     GeoJSON LineStrings (lng, lat), sample paths on OSM roads
data/landmarks.json            stop/landmark positions snapped to OSM roads
data/boarding_points.json      boarding locations per route + direction
data/dropoff_points.json       drop-off locations
data/loading_points.json       former loading-point records, retained but no longer read
data/transfer_points.json      transfer locations + routes that serve them
data/fares.json                fare references per vehicle type
data/road_restrictions.json    prohibited variants with day/time/date windows
data/temporary_reroutes.json   approved overrides with effective periods
data/activity_log.json         administrative change history
```

Writes are protected with `flock`, written to a temporary file, re-decoded, then renamed;
the previous file is copied to `data/backups/` first.

## 6. Testing

```bash
php artisan test
```

110 tests / 690 assertions cover:

- landing page and planner load without login; sample-data notice visible
- route directory lists published routes only, hides drafts, filters by vehicle type,
  searches route names and stop names, shows an empty state, links every published card to
  a detail page that responds successfully, and writes nothing
- route detail shows stops, operating windows and fare reference, is case-insensitive on
  the code, renders the direction map configuration, rejects unknown/unpublished routes,
  and hides draft variants
- direct journey: two markers, no transfer, one fare, including the reverse Robinsons →
  City Hall direction (one ride, not two)
- a pinned spot beside the road resolves to a boardable position on the route and gets a
  walking instruction before the ride; a pinned destination adds a walking instruction after
  the drop-off; pinning both ends picks the board/alight pair with the shortest total walk; a
  pin farther than the configured walk limit from every active path returns a message
- rush-hour searches include a weekday peak notice, and an active verified one-way rule
  adds a road-change notice to the plan; both are sample advisories
- two-vehicle journey: three markers, two legs, transfer served by both routes, summed fare
- unverified discounts are **not** applied
- morning / evening / weekend variants selected at the right time; morning-only stops
  rejected in the afternoon; routes outside their schedule not offered
- unpublished routes never offered
- active one-way restriction blocks its variant; the same trip works outside the window
- stored LineString geometry used for legs
- approved reroute overrides geometry inside its period; expired reroute ignored
- commuter searches write nothing to `data/`
- admin pages require sign-in; wrong password rejected; sign-out clears the session
- editor role cannot publish; publisher role can
- geometry save works, out-of-area and single-point paths are rejected
- GeoJSON export, duplicate route code rejection, draft creation
- map overview filters by jeepney/multicab
- a missing direction can be created, duplicate directions and foreign schedules are rejected
- editors cannot create or save a published variant; publishers can
- a variant without a drawn path is never offered
- the Points page and its sidebar entry are gone; landmarks remain the place register
- stop order is saved exactly as submitted, duplicates collapse, clearing stops persists,
  unknown landmarks are rejected, and reversing the order changes which trips the planner allows
- a direction can be duplicated from an existing path (geometry copied into a new independent
  record, stop order copied or skipped), targets that already exist are rejected, a variant
  from another route cannot be duplicated, and editors cannot duplicate as published
- the editor shows every landmark on the map and creates the reverse direction in one
  action with reversed path and stop order
- landmarks can be created, edited and deleted; duplicate names and coordinates outside the
  city area are rejected, and a landmark still referenced by routes, stop orders, points or
  reroutes cannot be deleted
- fare references can be created, edited and deleted; only administrators and publishers can
  mark a reference verified, and a reference attached to a route cannot be deleted; a route
  cannot use a fare reference for the other vehicle type
- schedules can be created, edited and deleted; overlapping windows on the same route are
  rejected while the same window on another route is allowed
- restrictions and temporary reroutes can be created, edited and deleted, and unknown
  variants, geometries or stops are rejected
- an exported/uploaded GeoJSON LineString can be imported onto a direction without touching
  the original geometry, and a file with no LineString is rejected
- the activity log can be searched, and catalogue writes require a signed-in administrator
- snapping reports unavailable when OSRM is not configured
- `data/` files are not publicly reachable

Tests run against a temporary copy of `data/`, so the real records are not modified.

### Last live check (manual)

Served with `php artisan serve` on port 8123 and checked over HTTP on 2026-12-04:

- `/routes` and `/routes/J01` return 200; the draft route `J03` and an unknown code return 404
- the directory lists exactly the four published routes (J01, J02, M01, M02) and links each
  to its detail page; `?q=Real Street` returns one route and `?vehicle=multicab` returns two
- `css/routes.css`, `js/route-directory-map.js`, `css/landing.css` and `css/app.css` return 200
- the detail page renders Leaflet, the `#route-map-config` payload and all eight J01 variants
- screenshots captured in headless Chrome (1440px desktop and 390px mobile emulation) showed
  the map tiles loading, directional paths drawn with numbered stops 1–5, and a stacked mobile
  layout with no horizontal overflow (`scrollWidth` 390 = viewport 390 on both pages)

### Testing route time windows

`SAKAY_ALLOW_TIME_OVERRIDE` is enabled outside production, so `/plan` shows an optional
"preview another date and time" field and `POST /api/journeys` accepts `"at": "2026-12-02 06:30"`.
Everyone else gets the real Asia/Manila clock. Disable with `SAKAY_ALLOW_TIME_OVERRIDE=false`
in `.env`.

## 7. Optional road snapping (not configured at runtime)

`RoadSnappingService` calls an OSRM `/match` endpoint only when `OSRM_BASE_URL` is set.
Runtime snapping is **not configured here**, and the app says so. Manual drawing is always
available, and a snapped path is only a suggestion that TOMECO personnel must inspect,
accept or reject.

The shipped `data/route_geometries.json` sample paths were rebuilt offline from each
direction's ordered stops through the public OSRM demo server, so the drawn line follows
OpenStreetMap roads. They remain **sample data**, not field-verified TOMECO paths; rerun
`node tools/snap-sample-geometries.mjs --snap-landmarks` after changing the sample stops.

```dotenv
OSRM_BASE_URL=
OSRM_PROFILE=driving
SAKAY_WALK_OSRM_PROFILE=foot
SAKAY_WALK_DETOUR_FACTOR=1.35
SAKAY_MAX_WALK_METRES=500
SAKAY_ROAD_SIDE_METRES=12
SAKAY_ROAD_MAX_SIDE_METRES=35
```

With `OSRM_BASE_URL` set, the journey planner also measures walking segments through the
foot profile instead of estimating them.

The route path is the road centreline. A point within `SAKAY_ROAD_SIDE_METRES` of it has no
claimed kerb. A point up to `SAKAY_ROAD_MAX_SIDE_METRES` away is on the left or right of the
travel direction, so a left-kerb point is not boarded without a measured crossing. Farther
than that, the point is off the carriageway (a side street or a lot), not on the opposite
kerb, so its walk to the route is measured as usual.

### Importing more landmarks

`tools/import-landmarks.mjs` geocodes the names in
`tools/landmark-candidates.txt` (one place per line, `#` comments) and appends the
results to `data/landmarks.json`. It keeps only places inside the Tacloban core
bounding box, skips names already present, skips results within 40 m of an existing
landmark, backs up the file first, and never prints the key.

```bash
node tools/import-landmarks.mjs --provider=nominatim --limit=100
node tools/snap-sample-geometries.mjs --snap-landmarks
```

Providers are `maptiler`, `geoapify`, `locationiq`, `opencage` and `nominatim`.
Set the matching key in `.env` (`MAPTILER_KEY`, `GEOAPIFY_KEY`, `LOCATIONIQ_KEY`,
`OPENCAGE_KEY`). `nominatim` needs no key but honours `GEOCODER_CONTACT` in its
`User-Agent`, and the tool spaces its requests to respect the free service. Add `--dry-run` to preview without writing.

The current 115 landmarks were imported with the free OpenStreetMap geocoder and
snapped with OSRM, which is why the file still calls itself sample data. A geocoder
finds the place, not the curb-side waiting spot, so TOMECO must still field-check it.

## 8. Known limitations (be honest about these)

- JSON storage is a prototype. Concurrent administrators can overwrite each other; a shared
  deployment needs MySQL with proper transactions/locking and a real audit table.
- Administrative accounts already use Laravel's database guard, but the seeded passwords
  are public defaults and must be changed before deployment.
- Sample route geometry follows OSM roads after the offline OSRM rebuild, but it is not
  field-verified TOMECO geometry and must be reviewed in the map editor before
  publication. One-way roads can make the return path differ from the outbound path.
- Walking distances are measured on OSRM's foot profile only when a routing server is
  configured. Without one they are conservative estimates (straight line × detour factor),
  always labelled as estimates in the instructions, and the dashed map line is the direct
  line rather than a footpath. Every walking segment must still be within the 500 m limit,
  and a pin farther than that from every active route is rejected. Rush-hour windows are
  sample estimates, not live crowding data.
- Landmark coordinates are sample points snapped to the nearest OSM road for map alignment;
  the exact curb-side waiting position still needs field verification.
- LTFRB approval is recorded as a flag/reference only. The system does not perform or imply
  regulatory approval.
- No commuter accounts, search history or location history are stored, by design.
- HTTPS, deployment hardening, CSRF/session configuration for production, and backups off
  the local disk are out of scope for this prototype.

## 9. Next steps before real use

1. Obtain verified routes, stops, transfer points, schedules, observed rush-hour windows
   and LTFRB fare matrices.
2. Replace sample `data/*.json` records (or migrate to MySQL behind the same provider API).
3. Draw and field-check outbound and return geometry per variant in the map editor.
4. Configure OSRM, if snapping is wanted, and test it against the local road network.
5. Change the seeded account passwords and manage administrator/editor/publisher roles in
   the `users` table.
6. Put your photograph at `public/images/tacloban-hero.jpg`.
