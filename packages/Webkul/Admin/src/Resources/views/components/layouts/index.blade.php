<!DOCTYPE html>

<html
    class="{{ request()->cookie('dark_mode') ? 'dark' : '' }}"
    lang="{{ app()->getLocale() }}"
    dir="{{ in_array(app()->getLocale(), ['fa', 'ar']) ? 'rtl' : 'ltr' }}"
>

<head>

    {!! view_render_event('admin.layout.head.before') !!}

    <title>{{ $title }} — {{ config('app.name') }}</title>

    <meta charset="UTF-8">

    <meta
        http-equiv="X-UA-Compatible"
        content="IE=edge"
    >
    <meta
        http-equiv="content-language"
        content="{{ app()->getLocale() }}"
    >

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >
    <meta
        name="base-url"
        content="{{ url()->to('/') }}"
    >
    <meta
        name="currency"
        content="{{
            json_encode([
                'code' => config('app.currency'),
                'symbol' => core()->currencySymbol(config('app.currency'))])
            }}
        "
    >

    @stack('meta')

    {{
        vite()->set(['src/Resources/assets/css/app.css', 'src/Resources/assets/js/app.js'])
    }}

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@100..900&display=swap"
        rel="stylesheet"
    />

    <link
        rel="preload"
        as="image"
        href="{{ url('cache/logo/bagisto.png') }}"
    >

    @if ($favicon = core()->getConfigData('general.general.admin_logo.favicon_image'))
        <link
            type="image/x-icon"
            href="{{ Storage::url($favicon) }}"
            rel="shortcut icon"
            sizes="16x16"
        >
    @else
        <link
            type="image/x-icon"
            href="{{ vite()->asset('images/favicon.ico') }}"
            rel="shortcut icon"
            sizes="16x16"
        />
    @endif

    @php
        $brandColor = core()->getConfigData('general.settings.menu_color.brand_color') ?? '#0E90D9';
    @endphp

    @stack('styles')

    <style>
        :root {
            --brand-color: {{ $brandColor }};
        }

        {!! core()->getConfigData('general.content.custom_scripts.custom_css') !!}
    </style>

    {!! view_render_event('admin.layout.head.after') !!}
</head>

<body class="h-full font-inter dark:bg-gray-950">
    {!! view_render_event('admin.layout.body.before') !!}

    <div
        id="app"
        class="h-full"
    >
        <!-- Flash Message Blade Component -->
        <x-admin::flash-group />

        <!-- Confirm Modal Blade Component -->
        <x-admin::modal.confirm />

        {!! view_render_event('admin.layout.content.before') !!}

        <!-- Page Header Blade Component -->
        <x-admin::layouts.header />

        <div
            class="group/container {{ request()->cookie('sidebar_collapsed') ?? 0 ? 'sidebar-collapsed' : 'sidebar-not-collapsed' }} flex gap-4"
            ref="appLayout"
        >
            <!-- Page Sidebar Blade Component -->
            <x-admin::layouts.sidebar.desktop />

            @php
                $showPoweredBy = ! request()->routeIs('admin.leads.index');
            @endphp

            <div class="flex min-h-[calc(100vh-62px)] max-w-full flex-1 flex-col bg-gray-100 pt-3 transition-all duration-300 dark:bg-gray-950">
                <!-- Page Content Blade Component -->
                <div class="px-4 pb-4 transition-all duration-300 lg:ltr:pl-[215px] lg:group-[.sidebar-collapsed]/container:ltr:pl-[85px] lg:rtl:pr-[215px] lg:group-[.sidebar-collapsed]/container:rtl:pr-[85px]">
                    {{ $slot }}
                </div>

                @if ($showPoweredBy)
                    <!-- Powered By -->
                    <div class="mt-auto">
                        <div class="border-t bg-white py-5 text-center text-sm font-normal dark:border-gray-800 dark:bg-gray-900 dark:text-white max-md:py-3">
                            <p>ASM.CRM</p>
                        </div>
                    </div>
                @endif
            </div>
        </div>

        {!! view_render_event('admin.layout.content.after') !!}
    </div>

    {!! view_render_event('admin.layout.body.after') !!}

    <style>#ru-dictation [hidden]{display:none!important}</style>
    <dialog id="ru-dictation" style="margin:auto;padding:20px;border-radius:12px;width:min(92vw,460px)" data-endpoint="{{ route('admin.dictation.ru', [], false) }}" data-token="{{ csrf_token() }}">
        <strong>Диктовка RU</strong>
        <p role="status" style="margin:12px 0"></p>
        <textarea hidden aria-label="Правка диктовки" rows="5" style="width:100%;border:1px solid #888"></textarea>
        <button type="button" class="primary-button">Остановить</button>
        <button type="button" hidden class="primary-button">Добавить</button>
        <button type="button" class="px-2">Отмена</button>
    </dialog>
    <script>
(() => {
    function wav(samples) {
        const view = new DataView(new ArrayBuffer(44 + samples.length * 2));
        for (const [offset, label] of [[0,'RIFF'],[8,'WAVEfmt '],[36,'data']])
            [...label].forEach((ch,i) => view.setUint8(offset+i,ch.charCodeAt(0)));
        for (const [offset,n] of [[4,view.byteLength-8],[16,16],[24,16000],[28,32000],[40,view.byteLength-44]])
            view.setUint32(offset,n,true);
        for (const [offset,n] of [[20,1],[22,1],[32,2],[34,16]]) view.setUint16(offset,n,true);
        samples.forEach((v,i) => view.setInt16(44+i*2,Math.max(-32768,Math.min(32767,v*32768)),true));
        return view.buffer;
    }
    const modal = document.querySelector('#ru-dictation');
    const [stop,apply,cancel] = modal.querySelectorAll('button');
    const status = modal.querySelector('p'), draft = modal.querySelector('textarea');
    modal.onclick = e => e.stopPropagation();
    let active;
    document.addEventListener('click', async e => {
        const button = e.target.closest('button[data-ru]');
        if (!button || active || button.disabled) return;
        const search = button.dataset.ru === 'search';
        const field = button.parentElement.querySelector(search ? 'input.peer' : 'textarea');
        if (!field || field.disabled || field.readOnly) return;
        const initial = field.value, url = location.href, channel = button.dataset.channel;
        const abort = new AbortController();
        let recorder,stream,timer,deadline;
        const release = () => {
            clearTimeout(timer);
            if (recorder?.state === 'recording') recorder.stop();
            stream?.getTracks().forEach(t => t.stop());
            stream = null;
            stop.disabled = true;
        };
        const close = () => {
            clearTimeout(deadline);
            abort.abort();
            release();
            active = null;
            draft.value = '';
            modal.close();
        };
        const fail = () => {
            if (abort.signal.aborted) return;
            release();
            status.textContent = 'Не удалось распознать речь. Закройте окно и попробуйте снова.';
        };
        modal.oncancel = event => {event.preventDefault(); close();};
        cancel.onclick = close;
        stop.onclick = release;
        apply.textContent = search ? 'Добавить и искать' : 'Добавить в конец';
        apply.onclick = () => {
            const text = draft.value.trim();
            const value = initial + (initial && !/\s$/.test(initial) ? ' ' : '') + text;
            if (apply.hidden || !text || field.value !== initial || !field.isConnected || !button.isConnected ||
                field.disabled || field.readOnly || button.disabled || button.dataset.channel !== channel ||
                url !== location.href || !field.getClientRects().length ||
                (field.maxLength >= 0 && value.length > field.maxLength) ||
                (search && (value.length < 2 || /[;&?#=]/.test(value)))) {
                status.textContent = 'Проверьте длину, символы и исходное поле. Текст не вставлен.';
                return;
            }
            close();
            field.value = value;
            field.dispatchEvent(new Event(search ? 'change' : 'input',{bubbles:true}));
        };
        draft.hidden = apply.hidden = apply.disabled = stop.disabled = true;
        status.textContent = 'Разрешите микрофон для диктовки на русском.';
        modal.showModal();
        active = close;
        try {
            stream = await navigator.mediaDevices.getUserMedia({audio:true});
            if (abort.signal.aborted) {stream.getTracks().forEach(t => t.stop()); return;}
            recorder = new MediaRecorder(stream);
            const chunks = [];
            recorder.ondataavailable = ev => chunks.push(ev.data);
            recorder.onerror = () => {recorder.onstop = null; fail();};
            recorder.onstop = async () => {
                if (abort.signal.aborted) return;
                release();
                status.textContent = 'Распознавание на сервере CRM…';
                try {
                    const ctx = new OfflineAudioContext(1,1,16000);
                    const decoded = await ctx.decodeAudioData(await new Blob(chunks).arrayBuffer());
                    if (abort.signal.aborted) return;
                    deadline = setTimeout(close,165000);
                    const response = await fetch(modal.dataset.endpoint,{
                        method:'POST',mode:'same-origin',redirect:'error',signal:abort.signal,
                        headers:{'Content-Type':'audio/wav','X-Audio-Language':'ru','X-CSRF-TOKEN':modal.dataset.token,'Accept':'application/json'},
                        body:wav(decoded.getChannelData(0))
                    });
                    if (abort.signal.aborted) return;
                    clearTimeout(deadline);
                    if (response.status === 204) {status.textContent = 'Речь не обнаружена.'; return;}
                    if (!response.ok) throw Error();
                    const {text} = await response.json();
                    if (abort.signal.aborted) return;
                    draft.value = text;
                    draft.hidden = apply.hidden = apply.disabled = false;
                    status.textContent = 'Проверьте и исправьте текст перед добавлением.';
                    draft.focus();
                } catch {clearTimeout(deadline); fail();}
            };
            recorder.start();
            stop.disabled = false;
            status.textContent = 'Идёт запись на русском, до 45 секунд.';
            timer = setTimeout(release,45000);
        } catch {clearTimeout(deadline); fail();}
    });
    window.addEventListener('pagehide',() => active?.());
    document.addEventListener('visibilitychange',() => {if (document.hidden) active?.();});
})();
    </script>
    @stack('scripts')

    {!! view_render_event('admin.layout.vue-app-mount.before') !!}

    <script>
        /**
         * Load event, the purpose of using the event is to mount the application
         * after all of our `Vue` components which is present in blade file have
         * been registered in the app. No matter what `app.mount()` should be
         * called in the last.
         */
        window.addEventListener("load", function(event) {
            app.mount("#app");
        });
    </script>

    {!! view_render_event('admin.layout.vue-app-mount.after') !!}
</body>

</html>
