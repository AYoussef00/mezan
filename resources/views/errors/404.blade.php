<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Locales::dir() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,follow">
    <title>404 | {{ config('seo.site_name', 'mezan') }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @vite(['resources/css/marketing.css'])
</head>
<body class="min-h-screen bg-white antialiased flex flex-col items-center justify-center px-6 py-16 text-center">
    <main class="max-w-lg">
        <p class="inline-flex items-center gap-2 rounded-full bg-[#0a0e24]/5 px-4 py-1.5 text-xs font-bold text-[#12b886]">
            404 · {{ app()->getLocale() === 'en' ? 'Page not found' : 'الصفحة غير موجودة' }}
        </p>
        <h1 class="mt-5 text-3xl font-extrabold text-[#0a0e24] sm:text-4xl">
            {{ app()->getLocale() === 'en' ? 'We could not find the page you are looking for' : 'عذراً، الصفحة التي تبحث عنها غير موجودة' }}
        </h1>
        <p class="mt-4 text-base leading-8 text-slate-600">
            {{ app()->getLocale() === 'en' ? 'The link may have been moved or typed incorrectly. Return to the mezan homepage to continue.' : 'قد يكون الرابط قد تم نقله أو كتابته بشكل غير صحيح. يمكنك العودة إلى الصفحة الرئيسية لـ ميزان للمتابعة.' }}
        </p>
        <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
            <a href="{{ route('home') }}" class="inline-flex h-12 items-center justify-center rounded-xl bg-[#12b886] px-6 text-sm font-bold text-white shadow-sm transition hover:bg-[#0ea376]">
                {{ app()->getLocale() === 'en' ? 'Back to homepage' : 'العودة إلى الرئيسية' }}
            </a>
            <a href="{{ route('marketing.accounting-software') }}" class="inline-flex h-12 items-center justify-center rounded-xl border border-slate-200 px-6 text-sm font-semibold text-[#0a0e24] transition hover:bg-slate-50">
                {{ app()->getLocale() === 'en' ? 'Explore mezan' : 'تعرّف على ميزان' }}
            </a>
        </div>
    </main>
</body>
</html>
