@if (isset($lead))
    @php
        $manualDealColor = \Illuminate\Support\Facades\DB::table('lead_manual_colors')->where('lead_id', $lead->id)->value('color');
        $dealColorPalette = ['red' => ['Красный', '#e74c4c', '#fff0ef'], 'green' => ['Зелёный', '#2ca85b', '#ecf8ee'], 'blue' => ['Синий', '#3484df', '#edf5ff'], 'yellow' => ['Жёлтый', '#efc329', '#fff9df']];
    @endphp
    <section class="deal-colors border-b border-gray-300 p-4" aria-label="Цвет сделки" data-deal-color="{{ $manualDealColor }}">
        <div class="mb-2 text-sm font-semibold">Цвет сделки</div>
        @if (bouncer()->hasPermission('leads.edit'))
        <form action="{{ route('admin.leads.color.update', $lead->id) }}" method="POST" class="flex flex-wrap items-center gap-3">
            @csrf
            @foreach ($dealColorPalette as $key => [$label, $swatch, $pastel])
                <button type="submit" name="color" value="{{ $key }}" aria-label="{{ $label }}" aria-pressed="{{ $manualDealColor === $key ? 'true' : 'false' }}" title="{{ $label }}" style="width:44px;height:44px;border-radius:50%;background:{{ $swatch }};border:3px solid white;box-shadow:0 0 0 {{ $manualDealColor === $key ? '3px #263548' : '1px #bec7cf' }}"></button>
            @endforeach
            <button type="submit" name="color" value="none" class="text-sm underline">Снять цвет</button>
        </form>
        @endif
        <script>{ const el=document.currentScript.closest('.deal-colors').parentElement; const bg=@json($dealColorPalette[$manualDealColor][2] ?? ''); el.style.backgroundColor=bg; if(bg) el.classList.add('manual-deal-colored'); }</script>
        <style>.manual-deal-colored .dark\:text-white,.manual-deal-colored .dark\:text-gray-200{color:#1f2937!important}</style>
    </section>
@endif
@php
    $waPersonId = $waPersonId ?? ($lead->person_id ?? null);
    $waConversations = $waConversations ?? ($waPersonId ? app(\App\Http\Controllers\WhatsAppBridgeController::class)->conversationsForPerson((int)$waPersonId) : collect());
@endphp
<section aria-label="Чат" class="border-b border-gray-300 p-4 dark:border-gray-800">
    <h2 class="mb-2 font-semibold dark:text-white">Чат</h2>
    @foreach ($waConversations as $waConversation)
        <v-wa-inline url="{{ route('admin.whatsapp.conversations.inline', $waConversation->id) }}" panel-key="wa-inline-{{ auth()->guard('user')->id() }}-{{ $waConversation->id }}" label="{{ isset($waConversation->bound_id) && $waConversation->bound_id && !$waConversation->canonical_phone ? 'Архив · только чтение' : 'Переписка' }}"></v-wa-inline>
    @endforeach
        @if (isset($lead) || isset($person))
            @php $waCardKind = isset($lead) ? 'lead' : 'person'; $waCardId = isset($lead) ? $lead->id : $person->id; @endphp
            <v-wa-inline url="{{ route('admin.whatsapp.card.inline', [$waCardKind, $waCardId]) }}" panel-key="wa-card-{{ auth()->guard('user')->id() }}-{{ $waCardKind }}-{{ $waCardId }}" label="Новое сообщение" first="1"></v-wa-inline>
        @elseif ($waConversations->isEmpty())
            <p class="text-sm">Связанной переписки пока нет. Отправка из этого окна недоступна.</p>
        @endif
</section>
@pushOnce('styles')
<style>
.wa-history{background:#efeae2;padding:12px;display:flex;flex-direction:column;gap:5px;max-height:min(56vh,620px);overflow:auto;border-radius:10px;color:#122720}
.wa-bubble{align-self:flex-start;background:white;border-radius:2px 12px 12px;padding:8px 12px;max-width:84%;overflow-wrap:anywhere;box-shadow:0 1px 2px #152b221c}
.wa-bubble.out{align-self:flex-end;background:#d9fdd3;border-radius:12px 2px 12px 12px}.wa-bubble small{display:block;text-align:right;color:#53685e;font-size:11px}.wa-body{white-space:pre-wrap}.wa-date{align-self:center;border-radius:12px;padding:2px 9px;background:#fff;color:#45574e;font-size:12px;margin:5px}
</style>
@endPushOnce
@pushOnce('scripts')
<script type="text/x-template" id="wa-inline-template">
    <div class="border rounded p-3 mb-3">
        <p class="text-sm font-semibold">@{{ label }}</p>
        <div ref="history" class="wa-history" aria-live="polite">
            <p v-if="!loaded">Загрузка переписки…</p><p v-else-if="!messages.length">Сообщений пока нет.</p>
            <template v-for="(m,i) in messages" :key="i">
                <time v-if="!i || String(messages[i-1].time).slice(0,10)!==String(m.time).slice(0,10)" class="wa-date">@{{ String(m.time).slice(0,10).split('-').reverse().join('.') }}</time>
                <div class="wa-bubble" :class="{out:m.direction==='outbound'}">
                    <strong>@{{ m.direction==='inbound' ? 'Клиент' : (m.author || 'Мы') }}</strong>
                    <div class="wa-body">@{{ m.body }}</div><small>@{{ String(m.time).slice(11,16) }} · @{{ labels[m.status] || m.status }}</small>
                </div>
            </template>
        </div>
        <p class="text-sm" role="status">@{{ notice }}</p>
        <form v-if="canSend" class="mt-2" @submit.prevent="submit">
            <label v-if="channels.length > 1">Канал <select v-model="channel"><option v-for="c in channels" :key="c.id" :value="c.id">@{{ c.label }}</option></select></label>
            <textarea v-model="body" class="w-full border rounded p-2" maxlength="4096" required placeholder="Напишите сообщение" aria-label="Сообщение WhatsApp"></textarea>
            <button type="button" class="text-sm px-2" style="white-space:nowrap;color:#1671b8" data-ru="draft" :disabled="!!pending" :data-channel="channel">Диктовка RU</button>
            <button type="submit" class="primary-button mt-2" :disabled="!!pending">Отправить</button>
            <button type="button" class="mt-2" @click="refresh">Обновить</button>
            <button v-if="pending" type="button" class="mt-2" @click="newMessage">Начать новое сообщение</button>
        </form>
        <template v-else><p v-if="loaded" class="text-sm">Канал для отправки недоступен.</p><textarea disabled class="w-full border rounded p-2" placeholder="Отправка недоступна" aria-label="Сообщение"></textarea><button type="button" disabled>Отправить</button><button type="button" class="mt-2" @click="refresh">Обновить</button></template>
    </div>
</script>
<script type="module">
app.component('v-wa-inline',{
 template:'#wa-inline-template', props:['url','panelKey','label','first'],
 data(){return {activeUrl:this.url,channels:[],channel:'',messages:[],loaded:false,canSend:false,body:'',pending:null,notice:'',busy:false,timer:null,labels:{received:'Получено',submitted:'Передано в WhatsApp',sent:'Отправлено',delivered:'Доставлено',read:'Прочитано',played:'Прослушано',uncertain:'Статус неизвестен',sending:'Отправляется'}}},
 mounted(){try{this.pending=JSON.parse(sessionStorage.getItem(this.panelKey)||'null')}catch(_){this.pending=null} if(this.pending){this.body=this.pending.body;this.notice='Результат отправки неизвестен. Проверьте переписку.'} this.refresh();this.timer=setInterval(()=>this.refresh(),15000)},
 beforeUnmount(){clearInterval(this.timer)},
 methods:{
  save(){if(this.pending)sessionStorage.setItem(this.panelKey,JSON.stringify(this.pending));else sessionStorage.removeItem(this.panelKey)},
  async refresh(){if(this.busy||document.hidden)return;this.busy=true;try{const r=await fetch(this.activeUrl+(this.pending?'?request_id='+encodeURIComponent(this.pending.id):''),{credentials:'same-origin',headers:{Accept:'application/json'}});if(!r.ok)throw Error();const data=await r.json();const el=this.$refs.history;const follow=!this.loaded||(el&&el.scrollHeight-el.scrollTop-el.clientHeight<40);this.messages=data.messages;this.loaded=true;this.channels=data.channels||[];if(this.channels.length&&!this.channels.some(c=>c.id===this.channel))this.channel=this.channels[0].id;if(data.url)this.activeUrl=data.url;if(follow)this.$nextTick(()=>{const el=this.$refs.history;if(el)el.scrollTop=el.scrollHeight});this.canSend=data.canSend;if(this.pending){const found=data.requests.find(x=>x.id===this.pending.id);if(found&&found.state==='submitted'){this.pending=null;this.save();this.body='';this.notice='Передано в WhatsApp.'}}}catch(_){this.notice='Не удалось загрузить переписку. Попробуйте обновить.'}finally{this.busy=false}},
  async submit(){if(this.pending)return;const body=this.body.trim();if(!body)return;this.pending={id:crypto.randomUUID(),body};this.save();this.notice='Отправляем…';try{const r=await fetch(this.activeUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':@json(csrf_token())},body:JSON.stringify({body,request_id:this.pending.id,channel:this.channel})});const data=await r.json();if(data.url)this.activeUrl=data.url;if(data.state==='submitted'){this.pending=null;this.save();this.body='';this.notice='Передано в WhatsApp.'}else if(r.status>=400&&r.status<500&&r.status!==419){this.pending=null;this.save();this.notice=data.error||'Не удалось отправить сообщение.'}else this.notice=data.error||'Результат отправки неизвестен. Проверьте переписку.'}catch(_){this.notice='Результат отправки неизвестен. Проверьте переписку.'}await this.refresh()},
  newMessage(){if(!confirm('Проверьте переписку: предыдущее сообщение могло быть отправлено. Начать новое сообщение?'))return;this.pending=null;this.save();this.body='';this.notice=''}
 }
});
</script>
@endPushOnce
