/**
 * Campaign landing pages: lead form, ad attribution, product demo, sticky CTA
 * and the cookie choice that drives Google Consent Mode.
 */

const ATTRIBUTION_KEYS = [
    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
    'gclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid',
];
const ATTRIBUTION_STORE = 'mezan_attribution';
const ATTRIBUTION_TTL_MS = 90 * 24 * 60 * 60 * 1000;
const CONSENT_STORE = 'mezan_consent';

const track = (event, params = {}) => {
    if (typeof window.mezanTrack === 'function') {
        window.mezanTrack(event, params);
    }
};

const storage = {
    get(key) {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    set(key, value) {
        try {
            window.localStorage.setItem(key, value);
        } catch {
            // Private mode: attribution just won't survive a reload.
        }
    },
};

/**
 * Last ad click wins; a plain visit keeps the stored click for 90 days, the
 * lifetime of a Google Ads click id.
 */
export function captureAttribution(search = window.location.search, now = Date.now()) {
    const params = new URLSearchParams(search);
    const fresh = {};
    ATTRIBUTION_KEYS.forEach((key) => {
        const value = params.get(key);
        if (value) {
            fresh[key] = value.slice(0, 500);
        }
    });

    let stored = null;
    try {
        stored = JSON.parse(storage.get(ATTRIBUTION_STORE) || 'null');
    } catch {
        stored = null;
    }
    if (stored && now - (stored.at || 0) > ATTRIBUTION_TTL_MS) {
        stored = null;
    }

    if (Object.keys(fresh).length > 0 || !stored) {
        stored = {
            at: now,
            data: {
                ...fresh,
                landing: (window.location.pathname + search).slice(0, 500),
                referrer: (document.referrer || '').slice(0, 500),
            },
        };
        storage.set(ATTRIBUTION_STORE, JSON.stringify(stored));
    }

    return stored.data;
}

function initConsent() {
    const banner = document.querySelector('[data-campaign-consent]');
    if (!banner) {
        return;
    }

    if (!storage.get(CONSENT_STORE)) {
        banner.hidden = false;
    }

    banner.querySelectorAll('[data-consent]').forEach((button) => {
        button.addEventListener('click', () => {
            const choice = button.dataset.consent === 'all' ? 'all' : 'necessary';
            storage.set(CONSENT_STORE, choice);
            const state = choice === 'all' ? 'granted' : 'denied';
            // Consent Mode reads the Arguments object, not a plain array.
            (function consent() {
                window.dataLayer = window.dataLayer || [];
                window.dataLayer.push(arguments);
            })('consent', 'update', {
                ad_storage: state,
                ad_user_data: state,
                ad_personalization: state,
                analytics_storage: state,
            });
            banner.hidden = true;
        });
    });
}

function initDemo() {
    const root = document.querySelector('[data-campaign-demo]');
    if (!root) {
        return;
    }

    const tabs = [...root.querySelectorAll('[data-demo-tab]')];
    const panels = [...root.querySelectorAll('[data-demo-panel]')];
    const activate = (index, focus = false) => {
        tabs.forEach((tab, i) => {
            const on = i === index;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) {
                tab.focus();
            }
        });
        panels.forEach((panel, i) => {
            panel.hidden = i !== index;
        });
    };

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(index));
        tab.addEventListener('keydown', (event) => {
            const forward = ['ArrowDown', document.dir === 'rtl' ? 'ArrowLeft' : 'ArrowRight'];
            const back = ['ArrowUp', document.dir === 'rtl' ? 'ArrowRight' : 'ArrowLeft'];
            if (forward.includes(event.key)) {
                event.preventDefault();
                activate((index + 1) % tabs.length, true);
            } else if (back.includes(event.key)) {
                event.preventDefault();
                activate((index - 1 + tabs.length) % tabs.length, true);
            }
        });
    });
    activate(0);

    const toast = root.querySelector('[data-demo-toast]');
    const title = toast?.querySelector('[data-toast-title]');
    const detail = toast?.querySelector('[data-toast-detail]');
    if (!toast || !title || !detail || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    const offline = detail.textContent;
    let synced = false;
    window.setInterval(() => {
        synced = !synced;
        toast.classList.toggle('is-synced', synced);
        title.textContent = synced ? title.dataset.synced : title.dataset.queued;
        detail.textContent = synced ? detail.dataset.synced : offline;
    }, 3200);
}

function initSticky() {
    const bar = document.querySelector('[data-campaign-sticky]');
    const lead = document.getElementById('lead');
    if (!bar || !lead || !('IntersectionObserver' in window)) {
        return;
    }

    new IntersectionObserver(([entry]) => {
        bar.hidden = entry.isIntersecting;
    }).observe(lead);
}

function initCtaTracking() {
    document.querySelectorAll('[data-mezan-cta]').forEach((el) => {
        el.addEventListener('click', () => track('cta_click', { cta_id: el.dataset.mezanCta || 'unknown' }));
    });
}

export function nationalNumber(phone) {
    return String(phone || '').replace(/\D+/g, '').replace(/^0+/, '');
}

function initLeadForm() {
    const form = document.querySelector('[data-campaign-form]');
    if (!form) {
        return;
    }

    const panel = form.closest('#lead') || document;
    const success = panel.querySelector('[data-campaign-success]');
    const submit = form.querySelector('button[type="submit"]');
    const submitLabel = form.querySelector('[data-submit-label]');
    const campaign = form.dataset.campaign || 'unknown';
    const loadedAt = Date.now();
    const attribution = captureAttribution();
    const msg = (key) => form.dataset[`msg${key}`] || form.dataset.msgGeneric;

    const field = (name) => form.querySelector(`[name="${name}"]`);
    const showError = (name, message) => {
        const box = form.querySelector(`[data-error-for="${name}"]`);
        if (box) {
            box.textContent = message;
            box.hidden = false;
        }
        field(name)?.setAttribute('aria-invalid', 'true');
    };
    const clearError = (name) => {
        const box = form.querySelector(`[data-error-for="${name}"]`);
        if (box) {
            box.textContent = '';
            box.hidden = true;
        }
        field(name)?.removeAttribute('aria-invalid');
    };
    const clearAll = () => {
        form.querySelectorAll('[data-error-for]').forEach((box) => clearError(box.dataset.errorFor));
    };

    form.querySelectorAll('input, select').forEach((input) => {
        input.addEventListener(input.tagName === 'SELECT' || input.type === 'checkbox' ? 'change' : 'input', () => clearError(input.name));
    });

    let started = false;
    form.addEventListener('focusin', () => {
        if (!started) {
            started = true;
            track('form_start', { form_id: `campaign_${campaign}` });
        }
    });

    const values = () => {
        const data = new FormData(form);
        const get = (key) => String(data.get(key) || '').trim();

        return {
            business_status: get('business_status'),
            first_name: get('first_name'),
            last_name: get('last_name'),
            phone_country: get('phone_country'),
            phone: get('phone'),
            email: get('email'),
            company: get('company'),
            activity: get('activity'),
            size: get('size'),
            consent: data.get('consent') ? '1' : '',
            website: get('website'),
        };
    };

    const validate = (v) => {
        const errors = {};
        ['business_status', 'activity', 'size'].forEach((key) => {
            if (!v[key]) {
                errors[key] = msg('Choose');
            }
        });
        if (v.first_name.length < 2) errors.first_name = msg('FirstName');
        if (v.last_name.length < 2) errors.last_name = msg('LastName');
        if (v.company.length < 2) errors.company = msg('Company');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.email)) errors.email = msg('Email');
        const option = field('phone_country')?.selectedOptions?.[0];
        const pattern = option?.dataset.pattern ? new RegExp(option.dataset.pattern) : null;
        if (!pattern || !pattern.test(nationalNumber(v.phone))) errors.phone = msg('Phone');
        if (!v.consent) errors.consent = msg('Consent');

        return errors;
    };

    const conversion = (v) => {
        track('generate_lead', { form_id: `campaign_${campaign}`, campaign });
        const sendTo = form.dataset.sendTo;
        if (!sendTo || typeof window.gtag !== 'function') {
            return;
        }
        if (storage.get(CONSENT_STORE) === 'all') {
            const dial = field('phone_country')?.selectedOptions?.[0]?.dataset.dial || '';
            window.gtag('set', 'user_data', {
                email: v.email.toLowerCase(),
                phone_number: dial + nationalNumber(v.phone),
            });
        }
        window.gtag('event', 'conversion', { send_to: sendTo });
    };

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearAll();

        const v = values();
        const errors = validate(v);
        const keys = Object.keys(errors);
        if (keys.length > 0) {
            keys.forEach((key) => showError(key, errors[key]));
            field(keys[0])?.focus();
            track('form_error', { form_id: `campaign_${campaign}`, fields: keys.join(',') });
            return;
        }

        submit.disabled = true;
        const idleLabel = submitLabel?.textContent;
        if (submitLabel) submitLabel.textContent = form.dataset.submitting;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ ...v, elapsed_ms: Date.now() - loadedAt, attribution }),
            });

            if (!response.ok) {
                const payload = await response.json().catch(() => ({}));
                const serverErrors = payload.errors || {};
                const fields = Object.keys(serverErrors).filter((key) => form.querySelector(`[data-error-for="${key}"]`));
                if (response.status === 422 && fields.length > 0) {
                    fields.forEach((key) => showError(key, [].concat(serverErrors[key])[0]));
                    field(fields[0])?.focus();
                } else if (response.status === 419) {
                    showError('form', msg('Csrf'));
                } else if (response.status === 429) {
                    showError('form', msg('Throttle'));
                } else {
                    showError('form', payload.message || msg('Generic'));
                }
                return;
            }

            const body = success?.querySelector('[data-success-body]');
            if (body) {
                const dial = field('phone_country')?.selectedOptions?.[0]?.dataset.dial || '';
                body.textContent = (body.dataset.template || '').replace('__PHONE__', `${dial} ${nationalNumber(v.phone)}`.trim());
            }
            form.hidden = true;
            if (success) {
                success.hidden = false;
            }
            panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            conversion(v);
        } catch {
            showError('form', msg('Generic'));
        } finally {
            submit.disabled = false;
            if (submitLabel && idleLabel) submitLabel.textContent = idleLabel;
        }
    });
}

if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', () => {
        initConsent();
        initDemo();
        initSticky();
        initCtaTracking();
        initLeadForm();
    });
}
