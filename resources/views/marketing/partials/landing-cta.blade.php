<section class="px-5 py-16 lg:px-8">
    <div class="relative mx-auto max-w-5xl overflow-hidden rounded-3xl bg-brand-gradient px-6 py-14 text-center text-navy-foreground sm:px-12">
        <div class="pattern-geo-light absolute inset-0" aria-hidden="true"></div>
        <div class="relative">
            <h2 class="text-2xl font-bold sm:text-3xl">{{ $ctaTitle ?? 'ابدأ وأنت عارف وضع منشأتك.' }}</h2>
            <p class="mx-auto mt-4 max-w-xl text-lg leading-8 text-navy-foreground/80">{{ $ctaBody ?? 'شاركنا بيانات منشأتك، وفريق ميزان يساعدك في الخطوات الأولى لتفعيل حسابك.' }}</p>
            <a href="{{ $registerUrl ?? route('home').'#register' }}" data-mizan-cta="landing_cta" class="mt-8 inline-flex h-12 items-center justify-center rounded-lg bg-gold px-8 text-sm font-semibold text-navy transition hover:bg-gold/90">
                تعرّف على ميزان واطلب حسابك
            </a>
        </div>
    </div>
</section>
