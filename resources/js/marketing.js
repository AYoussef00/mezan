/**
 * Marketing landing interactions (Alpine-free vanilla JS).
 * Nav, showcase tabs, reveal-on-scroll, and contact form validation.
 */

function initNav() {
    const header = document.querySelector('[data-mezan-nav]');
    const toggle = document.querySelector('[data-mezan-nav-toggle]');
    const panel = document.querySelector('[data-mezan-nav-panel]');
    if (!header || !toggle || !panel) {
        return;
    }

    const syncScroll = () => {
        header.dataset.scrolled = window.scrollY > 12 ? 'true' : 'false';
        header.dataset.tone = 'light';
    };

    syncScroll();
    window.addEventListener('scroll', syncScroll, { passive: true });

    toggle.addEventListener('click', () => {
        const open = panel.hidden;
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        header.dataset.open = open ? 'true' : 'false';
    });

    panel.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => {
            panel.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            header.dataset.open = 'false';
        });
    });
}

function initPromoBar() {
    const bar = document.querySelector('[data-mezan-promo]');
    if (!bar) {
        return;
    }

    bar.querySelector('[data-mezan-promo-close]')?.addEventListener('click', () => {
        bar.remove();
        document.body.classList.remove('mezan-promo-on');
        document.cookie = 'mezan_promo_closed=1; max-age=604800; path=/; SameSite=Lax';
    });

    const countdown = bar.querySelector('[data-mezan-countdown]');
    const endsAt = Date.parse(countdown?.dataset.ends || '');
    if (!countdown || Number.isNaN(endsAt)) {
        return;
    }

    const units = {
        days: countdown.querySelector('[data-unit="days"]'),
        hours: countdown.querySelector('[data-unit="hours"]'),
        minutes: countdown.querySelector('[data-unit="minutes"]'),
    };

    const tick = () => {
        const left = Math.max(0, Math.floor((endsAt - Date.now()) / 1000));
        if (units.days) units.days.textContent = String(Math.floor(left / 86400));
        if (units.hours) units.hours.textContent = String(Math.floor((left % 86400) / 3600));
        if (units.minutes) units.minutes.textContent = String(Math.floor((left % 3600) / 60));
    };

    tick();
    window.setInterval(tick, 30000);
}

function initReveal() {
    document.querySelectorAll('[data-mezan-reveal]').forEach((el) => el.classList.add('is-visible'));
}

function initShowcase() {
    const root = document.querySelector('[data-mezan-showcase]');
    if (!root) {
        return;
    }

    const tabs = [...root.querySelectorAll('[data-showcase-tab]')];
    const panels = [...root.querySelectorAll('[data-showcase-panel]')];
    const urlEl = root.querySelector('[data-showcase-url]');

    const activate = (index) => {
        tabs.forEach((tab, i) => {
            const on = i === index;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.classList.toggle('bg-gold', on);
            tab.classList.toggle('text-navy', on);
            tab.classList.toggle('text-navy-foreground/70', !on);
        });
        panels.forEach((panel, i) => {
            panel.hidden = i !== index;
        });
        const active = tabs[index];
        if (urlEl && active) {
            urlEl.textContent = active.getAttribute('data-url') || 'app.mezan.sa';
        }
    };

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => activate(index));
    });

    activate(0);
}

function initContactForm() {
    const form = document.querySelector('[data-mezan-contact]');
    if (!form) {
        return;
    }

    const root = form.closest('#register') || form.parentElement || document;
    const success = root.querySelector('[data-mezan-contact-success]');
    const resetBtn = root.querySelector('[data-mezan-contact-reset]');
    const parseList = (raw, fallback) => {
        try {
            const parsed = JSON.parse(raw || '[]');
            return Array.isArray(parsed) ? parsed : fallback;
        } catch {
            return fallback;
        }
    };

    const activityTypes = parseList(form.dataset.activities, ['تجارة', 'خدمات', 'مقاولات', 'تقنية', 'نشاط آخر']);
    const teamSizes = parseList(form.dataset.teamSizes, ['1–10', '11–50', '51–100', 'أكثر من 100']);
    const needOptions = parseList(form.dataset.needs, [
        'الحسابات المالية',
        'الفواتير والمستحقات',
        'المبيعات والمشتريات',
        'التقارير المالية',
        'إدارة العمليات',
    ]);
    const phoneRe = /^(?:\+?966|0)?5\d{8}$/;
    const msg = {
        name: form.dataset.msgName || 'اكتب اسمك الكامل',
        company: form.dataset.msgCompany || 'اكتب اسم المنشأة',
        phone: form.dataset.msgPhone || 'رقم جوال سعودي غير صحيح، مثال: 05XXXXXXXX',
        email: form.dataset.msgEmail || 'البريد الإلكتروني غير صحيح',
        activity: form.dataset.msgActivity || 'اختر نوع النشاط',
        size: form.dataset.msgSize || 'اختر عدد العاملين',
        needs: form.dataset.msgNeeds || 'اختر جانب واحد على الأقل',
        generic: form.dataset.msgGeneric || 'تعذر استلام طلبك حالياً. حاول بعد قليل أو تواصل معنا مباشرة.',
        csrf: form.dataset.msgCsrf || 'انتهت صلاحية الجلسة. حدّث الصفحة وحاول مرة ثانية.',
    };
    const genericSubmitError = msg.generic;

    const clearErrors = () => {
        form.querySelectorAll('[data-error-for]').forEach((el) => {
            el.textContent = '';
            el.hidden = true;
        });
        form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
    };

    const clearError = (key) => {
        const box = form.querySelector(`[data-error-for="${key}"]`);
        const field = form.querySelector(`[name="${key}"], [data-field="${key}"]`);
        if (box) {
            box.textContent = '';
            box.hidden = true;
        }
        if (field) {
            field.removeAttribute('aria-invalid');
        }
    };

    const showError = (key, message) => {
        const box = form.querySelector(`[data-error-for="${key}"]`);
        const field = form.querySelector(`[name="${key}"], [data-field="${key}"]`);
        if (box) {
            box.textContent = message;
            box.hidden = false;
        }
        if (field) {
            field.setAttribute('aria-invalid', 'true');
        }
    };

    const selectedChip = (field) =>
        [...form.querySelectorAll(`[data-field="${field}"] [aria-checked="true"]`)].map((el) => el.dataset.value);

    form.querySelectorAll('[data-chip]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const group = btn.closest('[data-field]');
            const multi = group?.dataset.multi === 'true';
            if (!group) {
                return;
            }

            if (!multi) {
                group.querySelectorAll('[data-chip]').forEach((el) => el.setAttribute('aria-checked', 'false'));
                btn.setAttribute('aria-checked', 'true');
            } else {
                const on = btn.getAttribute('aria-checked') === 'true';
                btn.setAttribute('aria-checked', on ? 'false' : 'true');
            }

            group.querySelectorAll('[data-chip]').forEach((el) => {
                const on = el.getAttribute('aria-checked') === 'true';
                el.classList.toggle('border-primary', on);
                el.classList.toggle('bg-mint', on);
                el.classList.toggle('font-semibold', on);
                el.classList.toggle('text-primary', on);
            });

            const key = group.dataset.field;
            if (!key) {
                return;
            }

            const picked = selectedChip(key);
            if ((key === 'needs' && picked.length > 0) || (key !== 'needs' && picked.length === 1)) {
                clearError(key);
            }
        });
    });

    ['name', 'company', 'phone', 'email'].forEach((key) => {
        const input = form.querySelector(`[name="${key}"]`);
        input?.addEventListener('input', () => {
            if (String(input.value || '').trim() !== '') {
                clearError(key);
            }
        });
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearErrors();

        const data = new FormData(form);
        const name = String(data.get('name') || '').trim();
        const company = String(data.get('company') || '').trim();
        const phone = String(data.get('phone') || '').trim();
        const email = String(data.get('email') || '').trim();
        const activity = selectedChip('activity')[0];
        const size = selectedChip('size')[0];
        const needs = selectedChip('needs');

        let ok = true;
        if (name.length < 3) {
            showError('name', msg.name);
            ok = false;
        }
        if (company.length < 2) {
            showError('company', msg.company);
            ok = false;
        }
        if (!phoneRe.test(phone)) {
            showError('phone', msg.phone);
            ok = false;
        }
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            showError('email', msg.email);
            ok = false;
        }
        if (!activityTypes.includes(activity)) {
            showError('activity', msg.activity);
            ok = false;
        }
        if (!teamSizes.includes(size)) {
            showError('size', msg.size);
            ok = false;
        }
        if (!needs.length || needs.some((n) => !needOptions.includes(n))) {
            showError('needs', msg.needs);
            ok = false;
        }

        if (!ok || !success) {
            return;
        }

        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
            submitBtn.disabled = true;
        }

        try {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const response = await fetch('/interest-requests', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    name,
                    company,
                    phone,
                    email,
                    activity,
                    team_size: size,
                    needs,
                }),
            });

            if (!response.ok) {
                const payload = await response.json().catch(() => ({}));
                const errors = payload.errors || {};
                let shown = false;
                Object.entries(errors).forEach(([key, messages]) => {
                    const field = key === 'team_size' ? 'size' : key.replace(/\.\d+$/, '');
                    const message = Array.isArray(messages) ? messages[0] : String(messages);
                    showError(field, message);
                    shown = true;
                });
                if (!shown) {
                    const rawMessage = payload.message || '';
                    let message = genericSubmitError;
                    if (rawMessage === 'CSRF token mismatch.') {
                        message = msg.csrf;
                    } else if (rawMessage && rawMessage !== 'Server Error') {
                        message = rawMessage;
                    }
                    showError('email', message);
                }
                return;
            }

            form.hidden = true;
            success.hidden = false;
            if (typeof window.mezanTrack === 'function') {
                window.mezanTrack('generate_lead', { form_id: 'interest_request' });
                window.mezanTrack('form_submit', { form_id: 'interest_request' });
            }
        } catch {
            showError('email', genericSubmitError);
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
            }
        }
    });

    let formStarted = false;
    const markFormStart = () => {
        if (formStarted) {
            return;
        }
        formStarted = true;
        if (typeof window.mezanTrack === 'function') {
            window.mezanTrack('form_start', { form_id: 'interest_request' });
        }
    };
    form.addEventListener('focusin', markFormStart);
    form.querySelectorAll('[data-chip]').forEach((btn) => {
        btn.addEventListener('click', markFormStart);
    });

    resetBtn?.addEventListener('click', () => {
        form.reset();
        form.querySelectorAll('[data-chip]').forEach((el) => {
            el.setAttribute('aria-checked', 'false');
            el.classList.remove('border-primary', 'bg-mint', 'font-semibold', 'text-primary');
        });
        clearErrors();
        success.hidden = true;
        form.hidden = false;
        formStarted = false;
    });
}

function initHeroProgress() {
    const form = document.querySelector('[data-mezan-contact]');
    const root = document.querySelector('[data-mezan-progress]');
    if (!form || !root) {
        return;
    }

    const bar = root.querySelector('[data-mezan-progress-bar]');
    const steps = [...root.querySelectorAll('[data-step]')];
    const filled = (name) => String(form.querySelector(`[name="${name}"]`)?.value || '').trim() !== '';
    const picked = (field) => Boolean(form.querySelector(`[data-field="${field}"] [aria-checked="true"]`));

    const sync = () => {
        const done = [
            filled('name') && filled('company') && filled('phone') && filled('email'),
            picked('activity') && picked('size'),
            picked('needs'),
        ];
        const count = done.filter(Boolean).length;
        if (bar) {
            bar.style.width = `${(count / 3) * 100}%`;
        }
        steps.forEach((step, index) => {
            step.dataset.done = done[index] ? 'true' : 'false';
            step.dataset.active = !done[index] && done.slice(0, index).every(Boolean) ? 'true' : 'false';
        });
    };

    form.addEventListener('input', sync);
    form.addEventListener('click', () => queueMicrotask(sync));
    document.querySelector('[data-mezan-contact-reset]')?.addEventListener('click', () => queueMicrotask(sync));
    sync();
}

function initCtaTracking() {
    document.querySelectorAll('[data-mezan-cta]').forEach((el) => {
        el.addEventListener('click', () => {
            if (typeof window.mezanTrack !== 'function') {
                return;
            }
            window.mezanTrack('cta_click', {
                cta_id: el.getAttribute('data-mezan-cta') || 'unknown',
            });
        });
    });

    document.querySelectorAll('a[href^="tel:"], a[href^="mailto:"]').forEach((el) => {
        el.addEventListener('click', () => {
            if (typeof window.mezanTrack !== 'function') {
                return;
            }
            const href = el.getAttribute('href') || '';
            window.mezanTrack('contact_click', {
                channel: href.startsWith('tel:') ? 'phone' : 'email',
            });
        });
    });
}

function initEmailLinks() {
    document.querySelectorAll('[data-mezan-email]').forEach((link) => {
        const { u, d } = link.dataset;
        if (u && d) {
            link.href = `mailto:${u}@${d}`;
        }
    });
}

function initMobileCta() {
    const bar = document.querySelector('[data-mezan-mobile-cta]');
    const hero = document.querySelector('.mezan-hero__ctas');
    if (!bar || !hero || !('IntersectionObserver' in window)) {
        return;
    }

    const blockers = [document.querySelector('.mezan-banner-cta'), document.querySelector('.mezan-site-footer')].filter(Boolean);
    const state = { heroGone: false, blocked: new Set() };

    const render = () => {
        bar.classList.toggle('is-shown', state.heroGone && state.blocked.size === 0);
    };

    new IntersectionObserver(([entry]) => {
        state.heroGone = !entry.isIntersecting && entry.boundingClientRect.top < 0;
        render();
    }).observe(hero);

    const blockObserver = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                state.blocked.add(entry.target);
            } else {
                state.blocked.delete(entry.target);
            }
        });
        render();
    });
    blockers.forEach((el) => blockObserver.observe(el));
}

function initRegionMenu() {
    const root = document.querySelector('[data-mezan-region]');
    const trigger = root?.querySelector('[data-mezan-region-toggle]');
    const menu = root?.querySelector('[data-mezan-region-menu]');
    if (!root || !trigger || !menu) {
        return;
    }

    const labelEl = trigger.querySelector('[data-mezan-region-label]');
    const flagSlot = trigger.querySelector('[data-mezan-region-flag]');
    const options = [...menu.querySelectorAll('[data-region-option]')];

    const setOpen = (open) => {
        root.dataset.open = open ? 'true' : 'false';
        trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    };

    const applyCountry = (code) => {
        const target = options.find((btn) => btn.dataset.regionOption === code && !btn.disabled);
        if (!target) {
            return;
        }
        options.forEach((btn) => {
            const active = btn === target;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        if (labelEl && target.dataset.regionLabel) {
            labelEl.textContent = target.dataset.regionLabel;
        }
        const optionFlag = target.querySelector('svg');
        if (flagSlot && optionFlag) {
            flagSlot.innerHTML = optionFlag.outerHTML;
        }
    };

    try {
        const saved = window.localStorage.getItem('mezan_region');
        if (saved) {
            applyCountry(saved);
        }
    } catch {
        // ignore storage errors
    }

    trigger.addEventListener('click', (event) => {
        event.stopPropagation();
        setOpen(root.dataset.open !== 'true');
    });

    options.forEach((btn) => {
        if (btn.disabled) {
            return;
        }
        btn.addEventListener('click', () => {
            const code = btn.dataset.regionOption;
            if (!code) {
                return;
            }
            applyCountry(code);
            try {
                window.localStorage.setItem('mezan_region', code);
            } catch {
                // ignore storage errors
            }
            setOpen(false);
        });
    });

    document.addEventListener('click', (event) => {
        if (root.dataset.open === 'true' && !root.contains(event.target)) {
            setOpen(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && root.dataset.open === 'true') {
            setOpen(false);
            trigger.focus();
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initNav();
    initRegionMenu();
    initPromoBar();
    initReveal();
    initShowcase();
    initContactForm();
    initHeroProgress();
    initCtaTracking();
    initEmailLinks();
    initMobileCta();
});
