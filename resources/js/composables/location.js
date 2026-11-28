/**
 * Shopper location for nearby-first results. On most pages the browser prompt
 * only appears after the shopper taps "Near me"; the home feed uses autoLocate()
 * (no button): if location is already allowed it is used silently, and the
 * browser is asked at most once per device.
 * Coords live in localStorage (+ the server session / account) so we don't ask again.
 * Denied or unavailable → nothing breaks; results just aren't distance-ranked.
 */
import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import { postJson, xsrf } from '@/composables/http';

const KEY = 'neaby.near';
const REFRESH_MS = 30 * 60 * 1000;

export const nearState = reactive({ busy: false, error: null });

function saved() {
    try { return JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (_) { return null; }
}
function remember(v) {
    try { v ? localStorage.setItem(KEY, JSON.stringify(v)) : localStorage.removeItem(KEY); } catch (_) {}
}

function position(opts = {}) {
    return new Promise((resolve, reject) => {
        if (!('geolocation' in navigator)) return reject(new Error('unsupported'));
        navigator.geolocation.getCurrentPosition(resolve, reject, { enableHighAccuracy: false, timeout: 12000, maximumAge: 10 * 60 * 1000, ...opts });
    });
}

async function send(lat, lng) {
    const area = await postJson(route('location.store'), { lat, lng });
    remember({ lat, lng, city: area?.city || null, state: area?.state || null, at: Date.now() });
    return area;
}

/** From a user gesture ("Near me"): ask the browser, save, re-rank the current page. */
export async function enableLocation() {
    if (nearState.busy) return;
    nearState.busy = true;
    nearState.error = null;
    try {
        const pos = await position();
        await send(Number(pos.coords.latitude.toFixed(5)), Number(pos.coords.longitude.toFixed(5)));
        router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] });
    } catch (e) {
        nearState.error = e?.code === 1 ? 'denied' : 'unavailable';
    } finally {
        nearState.busy = false;
    }
}

export async function disableLocation() {
    remember(null);
    try {
        await fetch(route('location.destroy'), { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' } });
    } catch (_) {}
    router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] });
}

/**
 * On page load: if this browser shared a location before but the server session
 * forgot it (new session, signed out), restore it quietly. If permission is already
 * granted, refresh the fix every 30 min — never triggers a prompt.
 */
let synced = false;
export async function syncLocation(serverNear) {
    if (synced || typeof window === 'undefined') return;
    synced = true;
    const s = saved();
    if (!s) return;
    try {
        let granted = false;
        try { granted = (await navigator.permissions?.query({ name: 'geolocation' }))?.state === 'granted'; } catch (_) {}
        if (granted && Date.now() - (s.at || 0) > REFRESH_MS) {
            const pos = await position({ timeout: 8000 });
            await send(Number(pos.coords.latitude.toFixed(5)), Number(pos.coords.longitude.toFixed(5)));
            router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] });
        } else if (!serverNear?.precise) {
            await send(s.lat, s.lng);
            router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] });
        }
    } catch (_) { /* stay quiet */ }
}

/**
 * Home feed: no "Near me" button — when the device's location is on/allowed,
 * nearby items show automatically. Granted → fresh fix used quietly. Not decided
 * yet → ask once per device (remembered). Denied/unsupported → previously saved
 * coords (if any) are restored, otherwise nothing changes.
 */
const ASKED_KEY = 'neaby.near.asked';
let autoRan = false;
export async function autoLocate(serverNear) {
    if (autoRan || typeof window === 'undefined' || !('geolocation' in navigator)) return;
    autoRan = true;
    if (serverNear?.trip) return; // shopping for a trip: rank around the trip city instead
    let state = 'prompt';
    try { state = (await navigator.permissions?.query({ name: 'geolocation' }))?.state || 'prompt'; } catch (_) {}
    const s = saved();
    const fresh = s && Date.now() - (s.at || 0) < REFRESH_MS;
    let asked = false;
    try { asked = localStorage.getItem(ASKED_KEY) === '1'; } catch (_) {}

    if (state === 'denied' || (state === 'prompt' && asked)) {
        synced = false;
        return syncLocation(serverNear);
    }
    if (serverNear?.precise && fresh) return; // already ranking by this device's location
    try { localStorage.setItem(ASKED_KEY, '1'); } catch (_) {}
    nearState.busy = true;
    try {
        const pos = await position({ timeout: 10000 });
        await send(Number(pos.coords.latitude.toFixed(5)), Number(pos.coords.longitude.toFixed(5)));
        router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] });
    } catch (e) {
        nearState.error = e?.code === 1 ? 'denied' : 'unavailable';
        if (s && !serverNear?.precise) {
            try { await send(s.lat, s.lng); router.reload({ reset: ['feed', 'results', 'stores', 'nearby'] }); } catch (_) {}
        }
    } finally {
        nearState.busy = false;
    }
}
