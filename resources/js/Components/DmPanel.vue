<script setup>
import { ref, computed, nextTick, onMounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { MessagesSquare, Smile, Send } from 'lucide-vue-next';
import { useMessages, msgTime } from '@/useMessages';
import { factionText } from '@/faction';
import Avatar from '@/Components/Avatar.vue';
import { queryParam } from '@/url';
import { useNotifications } from '@/feeds';

const props = defineProps({
    opId: { type: String, required: true },
    me: Number,
    participants: { type: Array, default: () => [] },
    canModerate: { type: Boolean, default: false },
});

const others = computed(() => props.participants.filter((p) => p.user_id !== props.me));
const active = ref('op'); // 'op' = group op chat | <user_id> = a 1:1 DM
const isOp = computed(() => active.value === 'op');
const partner = computed(() => others.value.find((o) => o.user_id === active.value));

// avatar/faction lookup by user id (participants carry the avatar URL)
const byId = computed(() => Object.fromEntries(props.participants.map((p) => [p.user_id, p])));
const meP = computed(() => byId.value[props.me]);

const tabActive = 'bg-accent text-accent-ink border-accent font-semibold';
const tabIdle = 'border-line text-accent hover:border-accent/60';

const { messages, body, scroller, load, send, reset } = useMessages({
    urls: () => (isOp.value
        ? { get: `/ops/${props.opId}/chat` }
        : (active.value ? { get: `/ops/${props.opId}/dm/${active.value}` } : null)),
    isMine: (m) => (isOp.value ? m.user_id === props.me : m.mine),
    notifyFor: (m) => (isOp.value ? [`Op · ${m.user}`, m.body] : [`DM · ${partner.value?.callsign || 'agent'}`, m.body]),
});

// emoji picker for the message box (emojis are just unicode, so they render in messages as-is)
const inputEl = ref(null);
const showEmoji = ref(false);
const EMOJI_GROUPS = [
    { label: 'reactions', emojis: ['👍', '👎', '✅', '❌', '🔥', '💯', '🙏', '👀', '🎉', '❤️', '⭐', '💪', '😂', '😎', '🫡', '🥳', '👏', '🤔', '😅', '🤷', '🤯'] },
    { label: 'hands', emojis: ['👋', '🤝', '✊', '👊', '🙌', '🤙', '✌️', '👌', '🫶', '🤞', '🖐️', '🤛', '🤜', '🤲'] },
    { label: 'tactical', emojis: ['🎯', '📍', '🔑', '🛡️', '⚡', '💥', '🚀', '⚠️', '🧭', '📡', '🔋', '🏃', '🚗', '⏱️', '🆘', '☠️', '👁️', '🔦', '🗺️', '🚩', '🚲'] },
    { label: 'status', emojis: ['🟢', '🟡', '🔴', '🔵', '✋', '⏳', '📶', '🌧️', '🌫️', '☀️', '🌙', '🪫', '📴', '⛔'] },
];
function addEmoji(e) { body.value = (body.value || '') + e; inputEl.value?.focus(); }
function submitMsg() { send(); showEmoji.value = false; }

// tap a sender in the op chat → "@callsign " goes in at the cursor (once; a second tap just focuses the box)
const canMention = (m) => m.user_id !== props.me && !!byId.value[m.user_id]; // someone who left can't be pinged
function mention(callsign) {
    const el = inputEl.value;
    const text = body.value || '';
    let caret = el.selectionStart ?? text.length;
    if (!new RegExp(`@${callsign}(?![\\p{L}\\p{N}_-])`, 'iu').test(text)) {
        const before = text.slice(0, caret);
        const after = text.slice(caret).replace(/^ /, '');
        const tag = `${before && !/\s$/.test(before) ? ' ' : ''}@${callsign} `;
        body.value = before + tag + after;
        caret = before.length + tag.length;
    }
    el.focus(); // inside the tap itself, so phones open the keyboard
    nextTick(() => el.setSelectionRange(caret, caret));
}

// typing "@…" in the op chat lists matching agents above the box: tap one, or Tab/Enter on a keyboard.
// Read from the element, not `body`: v-model waits while a phone keyboard is still composing a word.
const field = ref({ text: '', caret: 0, focused: false });
function syncField() {
    const el = inputEl.value;
    if (el) field.value = { text: el.value, caret: el.selectionStart ?? el.value.length, focused: document.activeElement === el };
}
watch(body, syncField, { flush: 'post' }); // sent, emoji added, …
const token = computed(() => { // the "@par" the cursor is at the end of
    const { text, caret, focused } = field.value;
    const m = focused && isOp.value && text.slice(0, caret).match(/(?<![A-Za-z0-9])@([A-Za-z0-9]*)$/);
    return m ? { at: caret - m[1].length - 1, query: m[1].toLowerCase() } : null;
});
const dismissedAt = ref(null); // Esc closes the list for that "@" only
const suggestions = computed(() => {
    const t = token.value;
    if (!t || t.at === dismissedAt.value) return [];
    const names = others.value.map((p) => ({ name: p.callsign, faction: p.faction })).sort((a, b) => a.name.localeCompare(b.name));
    if (props.canModerate) names.push({ name: 'all', faction: null });
    const found = names.filter((n) => n.name.toLowerCase().startsWith(t.query));
    // already typed in full → nothing to complete, so Enter sends
    return found.length === 1 && found[0].name.toLowerCase() === t.query ? [] : found.slice(0, 6);
});
const highlighted = ref(0);
watch(() => token.value && `${token.value.at}:${token.value.query}`, () => { highlighted.value = 0; });
watch(() => token.value?.at, (at) => { if (at === undefined) dismissedAt.value = null; });

function complete(name) {
    const el = inputEl.value;
    const before = el.value.slice(0, token.value.at);
    const after = el.value.slice(field.value.caret).replace(/^[A-Za-z0-9]* ?/, '');
    const caret = before.length + name.length + 2;
    el.value = body.value = `${before}@${name} ${after}`; // both: v-model won't write the box mid-composition
    el.focus();
    el.setSelectionRange(caret, caret);
    syncField();
}
function onKeydown(e) {
    const list = suggestions.value;
    if (!list.length || e.isComposing) return;
    const move = { ArrowDown: 1, ArrowUp: -1 }[e.key];
    if (move) highlighted.value = (highlighted.value + move + list.length) % list.length;
    else if (e.key === 'Enter' || (e.key === 'Tab' && !e.shiftKey)) complete(list[highlighted.value].name);
    else if (e.key === 'Escape') { dismissedAt.value = token.value.at; e.stopPropagation(); }
    else return; // anything else (including Shift+Tab) behaves as usual
    e.preventDefault();
}

// op-chat moderation (delete your own / any as operative); DMs aren't deletable
async function del(m) {
    try {
        await window.axios.delete(`/ops/${props.opId}/chat/${m.id}`);
        messages.value = messages.value.filter((x) => x.id !== m.id);
    } catch (e) { /* */ }
}
function canDelete(m) { return isOp.value && (m.user_id === props.me || props.canModerate); }

// ---- unread indicator: which agents have an unread DM (from the notification feed) ----
const { items: feed, reload: reloadFeed } = useNotifications(7000);
const unreadIds = computed(() => { // senderId -> [notificationId, ...]
    const map = {};
    feed.value.forEach((n) => {
        const id = !n.read && n.type === 'dm' && Number(queryParam(n.url, 'dm'));
        if (id) (map[id] ??= []).push(n.id);
    });
    return map;
});
const unreadFrom = computed(() => new Set(Object.keys(unreadIds.value).map(Number)));
const opUnreadIds = computed(() => feed.value.filter((n) => !n.read && n.type === 'mention').map((n) => n.id)); // → the Op tab's dot
const opUnread = computed(() => opUnreadIds.value.length > 0);
async function markRead(ids) {
    if (!ids.length) return;
    feed.value.forEach((n) => { if (ids.includes(n.id)) n.read = true; }); // the dot goes at once
    await Promise.all(ids.map((id) => window.axios.post(`/notifications/${id}/read`).catch(() => {})));
    reloadFeed();
}
const markConvoRead = (senderId) => markRead(unreadIds.value[senderId] || []);
const markOpRead = () => markRead(opUnreadIds.value);

function pick(id) {
    active.value = id;
    reset();
    load();
    if (id === 'op') markOpRead();
    else markConvoRead(id);
}

// deep links: ?dm=<senderId> opens that DM; ?tab=op (a mention) opens the op chat
const page = usePage();
function openFromUrl() {
    const dm = Number(queryParam(page.url, 'dm'));
    if (dm && dm !== active.value && others.value.some((o) => o.user_id === dm)) { pick(dm); return; }
    if (queryParam(page.url, 'tab') === 'op' && !isOp.value) pick('op');
}

onMounted(openFromUrl);
watch(() => page.url, openFromUrl);
</script>

<template>
    <div class="flex flex-col h-full">
        <!-- tabs: the op group chat, then each agent for a 1:1 DM -->
        <div class="flex flex-wrap gap-1 px-1.5 py-2">
            <button @click="pick('op')" class="relative flex items-center gap-1 text-xs font-mono border rounded px-1.5 py-1 transition-colors"
                :class="isOp ? tabActive : tabIdle">
                <MessagesSquare :size="12" /> Op
                <span v-if="opUnread && !isOp" class="w-1.5 h-1.5 rounded-full bg-amber-400" title="new mention"></span>
            </button>
            <button v-for="p in others" :key="p.user_id" @click="pick(p.user_id)"
                class="relative flex items-center gap-1.5 text-xs font-mono border rounded px-1.5 py-1 transition-colors"
                :class="active === p.user_id ? tabActive : tabIdle">
                {{ p.callsign }}
                <span v-if="unreadFrom.has(p.user_id) && active !== p.user_id" class="w-1.5 h-1.5 rounded-full bg-amber-400" title="new message"></span>
            </button>
        </div>

        <div ref="scroller" class="flex-1 overflow-y-auto op-scroll px-1.5 py-2 space-y-2 min-h-0">
            <!-- op group chat: each sender shown, faction-coloured, with moderation -->
            <template v-if="isOp">
                <div v-for="m in messages" :key="m.id" class="group flex items-end gap-2" :class="m.user_id === me ? 'flex-row-reverse' : ''">
                    <Avatar :src="byId[m.user_id]?.avatar" :callsign="m.user" :faction="m.faction" :ring="byId[m.user_id]?.color" :size="36" class="shrink-0"
                        :class="{ 'cursor-pointer': canMention(m) }" @click="canMention(m) && mention(m.user)" />
                    <div class="flex flex-col min-w-0 max-w-[78%]" :class="m.user_id === me ? 'items-end' : 'items-start'">
                        <div class="flex items-baseline gap-1.5 text-[10px] font-mono mb-0.5 px-1" :class="m.user_id === me ? 'flex-row-reverse' : ''">
                            <button v-if="canMention(m)" type="button" @click="mention(m.user)" :title="`mention @${m.user}`" class="py-1 -my-1 hover:underline" :class="factionText(m.faction)">{{ m.user }}</button>
                            <span v-else :class="m.user_id === me ? 'text-accent' : factionText(m.faction)">{{ m.user_id === me ? 'you' : m.user }}</span>
                            <span class="text-ink-faint">{{ msgTime(m.at) }}</span>
                            <button v-if="canDelete(m)" @click="del(m)" title="delete message" class="opacity-0 group-hover:opacity-100 text-ink-faint hover:text-rose-400">×</button>
                        </div>
                        <div class="rounded px-3 py-2 text-sm leading-snug break-words text-ink text-left" :class="m.user_id === me ? 'bg-emerald-500/15' : 'bg-line/70'">{{ m.body }}</div>
                    </div>
                </div>
                <p v-if="!messages.length" class="text-center text-xs text-ink-faint py-4">No messages yet.</p>
            </template>
            <!-- 1:1 DM: you / partner -->
            <template v-else>
                <div v-for="m in messages" :key="m.id" class="flex items-end gap-2" :class="m.mine ? 'flex-row-reverse' : ''">
                    <Avatar :src="m.mine ? meP?.avatar : partner?.avatar" :callsign="(m.mine ? meP?.callsign : partner?.callsign) || ''" :faction="m.mine ? meP?.faction : partner?.faction" :ring="m.mine ? meP?.color : partner?.color" :size="36" class="shrink-0" />
                    <div class="flex flex-col min-w-0 max-w-[78%]" :class="m.mine ? 'items-end' : 'items-start'">
                        <div class="text-[10px] font-mono mb-0.5 px-1 text-ink-faint"><span class="text-accent">{{ m.mine ? 'you' : partner?.callsign }}</span> · {{ msgTime(m.at) }}</div>
                        <div class="rounded px-3 py-2 text-sm leading-snug break-words text-ink text-left" :class="m.mine ? 'bg-emerald-500/15' : 'bg-line/70'">{{ m.body }}</div>
                    </div>
                </div>
                <p v-if="!messages.length" class="text-center text-xs text-ink-faint py-4">No messages yet — say hi.</p>
            </template>
        </div>

        <div class="relative border-t border-line">
            <!-- emoji picker — compact popup with the main menu's pop/stagger animation (backdrop click closes) -->
            <div v-if="showEmoji" @click="showEmoji = false" class="fixed inset-0 z-30"></div>
            <Transition name="menu-pop">
                <div v-if="showEmoji" class="menu-stagger absolute bottom-full left-0 mb-2 z-40 w-64 max-h-56 overflow-y-auto op-scroll bg-surface border border-line rounded-lg shadow-xl p-2" style="transform-origin: bottom left;">
                    <div v-for="g in EMOJI_GROUPS" :key="g.label" class="mb-1.5 last:mb-0">
                        <div class="text-[9px] font-mono uppercase tracking-wide text-ink-faint px-0.5 mb-0.5">{{ g.label }}</div>
                        <div class="grid grid-cols-7 gap-0.5">
                            <button v-for="e in g.emojis" :key="e" type="button" @click="addEmoji(e)" class="text-lg leading-none aspect-square rounded hover:bg-emerald-500/15">{{ e }}</button>
                        </div>
                    </div>
                </div>
            </Transition>
            <!-- @mention suggestions; mousedown.prevent keeps the box focused (and the phone keyboard up) -->
            <ul v-if="suggestions.length" id="mention-list" role="listbox" class="absolute bottom-full left-1.5 right-1.5 mb-1 z-40 bg-surface border border-line rounded-lg shadow-xl p-1">
                <li v-for="(n, i) in suggestions" :key="n.name" :id="`mention-${i}`" role="option" :aria-selected="i === highlighted"
                    @mousedown.prevent @click="complete(n.name)" @mousemove="highlighted = i"
                    class="flex items-baseline gap-2 rounded px-2 py-1.5 text-sm font-mono cursor-pointer" :class="{ 'bg-emerald-500/15': i === highlighted }">
                    <span :class="n.faction ? factionText(n.faction) : 'text-accent'">@{{ n.name }}</span>
                    <span v-if="!n.faction" class="text-[10px] text-ink-faint">everyone on the op</span>
                </li>
            </ul>
            <form @submit.prevent="submitMsg" class="clear-resizer flex items-center gap-1.5 p-1.5">
                <button type="button" @click="showEmoji = !showEmoji" title="emoji"
                    class="shrink-0 w-7 h-7 flex items-center justify-center rounded text-ink-dim hover:text-accent hover:bg-emerald-500/10" :class="{ 'text-accent bg-emerald-500/10': showEmoji }"><Smile :size="18" /></button>
                <input ref="inputEl" v-model="body" spellcheck="true" autocomplete="off"
                    @input="syncField" @keyup="syncField" @click="syncField" @focus="syncField" @blur="syncField" @keydown="onKeydown"
                    :aria-controls="suggestions.length ? 'mention-list' : undefined" :aria-activedescendant="suggestions.length ? `mention-${highlighted}` : undefined" :placeholder="isOp ? (canModerate ? 'message the op… · @all to broadcast' : 'message the op…') : `message ${partner?.callsign || 'agent'}…`" maxlength="2000"
                    class="flex-1 min-w-0 bg-inset border border-line rounded px-1.5 py-1.5 text-sm focus:border-accent focus:outline-none" />
                <button type="submit" :disabled="!body.trim()" class="shrink-0 self-stretch flex items-center bg-accent hover:bg-emerald-400 text-accent-ink rounded px-2.5 disabled:opacity-40"><Send :size="15" /></button>
            </form>
        </div>
    </div>
</template>
