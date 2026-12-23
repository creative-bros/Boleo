<section class="dashboard-brand">
    <img
        class="dashboard-brand__logo"
        src="{{ asset('img/brand/logo-white-transparent.png') }}?v={{ filemtime(public_path('img/brand/logo-white-transparent.png')) }}"
        alt="Boleo Administradora"
    >
</section>

<section class="workspace-start" aria-labelledby="workspace-title">
    <div class="workspace-start__intro">
        <p class="eyebrow">Tu espacio de trabajo</p>
        <h2 id="workspace-title">¿Por dónde empezamos?</h2>
        <p>Accede a las herramientas de tu comunidad.</p>
    </div>
    <div class="workspace-shortcuts">
        @foreach ($navigation as $group)
            @foreach ($group['items'] as $item)
                @if ($item['key'] !== 'dashboard')
                    <a class="workspace-shortcut" href="{{ route($item['route']) }}">
                        <span><strong>{{ $item['label'] }}</strong><small>{{ $item['description'] }}</small></span>
                        <span aria-hidden="true">↗</span>
                    </a>
                @endif
            @endforeach
        @endforeach
    </div>
</section>
