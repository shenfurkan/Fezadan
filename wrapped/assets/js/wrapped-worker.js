/* global self */
/**
 * wrapped-worker.js - X arşivi (ZIP) ayrıştırma.
 * Dosya cihazda kalır: ağ isteği yok, dışarıya veri gönderilmez.
 */
'use strict';

const SIG_LOCAL = 0x04034b50;
const SIG_CENTRAL = 0x02014b50;
const SIG_EOCD = 0x06054b50;
const SIG_ZIP64_EOCD = 0x06064b50;
const SIG_ZIP64_LOCATOR = 0x07064b50;
const ZIP64_MARKER = 0xffffffff;

// EOCD + en uzun yorum (65535 bayt)
const EOCD_MAX_TAIL = 22 + 0xffff;
const DAY_MS = 86400000;

const NEEDED_RE = /(?:^|\/)data\/(tweets?|note[-_]?tweets?|like|account|followers?|following)(?:-part\d+)?\.js$/i;
const HASHTAG_RE = /(?<![\p{L}\p{N}_])#([\p{L}\p{N}_]+)/gu;
const MENTION_RE = /(^|[^A-Za-z0-9_@])@([A-Za-z0-9_]{1,15})/g;
const WORD_RE = /(?<![\p{L}\p{N}_#@])[\p{L}][\p{L}\p{N}'’_-]*/gu;
const STATUS_URL_RE = /(?:twitter|x)\.com\/([A-Za-z0-9_]{1,15})\/status\//i;
const MAX_WORDS = 20000;
const TOP_TWEETS = 10;
const STOP_WORDS = new Set([
    'acaba', 'ama', 'ancak', 'artık', 'aslında', 'bana', 'bazen', 'bazı', 'belki',
    'ben', 'bence', 'beni', 'benim', 'beri', 'bile', 'bir', 'biraz', 'birçok',
    'biri', 'birkaç', 'biz', 'bize', 'bizi', 'bizim', 'bu', 'buna', 'bunda',
    'bunları', 'bunu', 'bunun', 'çok', 'çünkü', 'da', 'daha', 'de', 'değil',
    'diye', 'eğer', 'elbette', 'en', 'gibi', 'hem', 'henüz', 'hep', 'her',
    'herhangi', 'hiç', 'hiçbir', 'için', 'ile', 'ise', 'işte', 'kadar', 'kendi',
    'ki', 'kim', 'mı', 'mi', 'mu', 'mü', 'nasıl', 'ne', 'neden', 'niçin', 'niye',
    'o', 'olarak', 'onlar', 'onlara', 'onları', 'onların', 'onu', 'onun', 'öyle',
    'sadece', 'sanki', 'şey', 'şeyi', 'şeyler', 'şu', 'şuna', 'şunu', 'şunun',
    'tüm', 'üzere', 'var', 've', 'veya', 'ya', 'yani', 'yine', 'yok'
]);

const MONTHS = {
    jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5,
    jul: 6, aug: 7, sep: 8, oct: 9, nov: 10, dec: 11
};

const ENTRY_ORDER = { account: 0, notes: 1, tweets: 2, likes: 3 };

const utf8 = new TextDecoder('utf-8');

function fail(code) {
    const error = new Error(code);
    error.code = code;
    return error;
}

function readU64(view, offset) {
    const low = view.getUint32(offset, true);
    const high = view.getUint32(offset + 4, true);
    return high * 0x100000000 + low;
}

async function readView(file, offset, length) {
    if (offset < 0 || length < 0 || offset + length > file.size) {
        throw fail('READ');
    }
    try {
        return new DataView(await file.slice(offset, offset + length).arrayBuffer());
    } catch (error) {
        throw fail('READ');
    }
}

function formatBytes(bytes) {
    if (bytes < 1024 * 1024) {
        return Math.round(bytes / 1024) + ' KB okundu';
    }
    return (bytes / (1024 * 1024)).toFixed(1).replace('.', ',') + ' MB okundu';
}

// --- ZIP ---

async function assertZip(file) {
    if (!file || typeof file.size !== 'number' || file.size < 22) {
        throw fail('NOT_ZIP');
    }
    let signature;
    try {
        signature = (await readView(file, 0, 4)).getUint32(0, true);
    } catch (error) {
        throw fail('NOT_ZIP');
    }
    if (signature !== SIG_LOCAL && signature !== SIG_EOCD) {
        throw fail('NOT_ZIP');
    }
}

async function findEocd(file) {
    const tailLength = Math.min(file.size, EOCD_MAX_TAIL);
    const tailOffset = file.size - tailLength;
    const view = await readView(file, tailOffset, tailLength);

    for (let pos = tailLength - 22; pos >= 0; pos--) {
        if (view.getUint32(pos, true) !== SIG_EOCD) {
            continue;
        }
        const commentLength = view.getUint16(pos + 20, true);
        if (pos + 22 + commentLength > tailLength) {
            continue;
        }
        return {
            absolute: tailOffset + pos,
            totalEntries: view.getUint16(pos + 10, true),
            cdSize: view.getUint32(pos + 12, true),
            cdOffset: view.getUint32(pos + 16, true)
        };
    }
    throw fail('READ');
}

// ZIP64: EOCD alanları 0xffff/0xffffffff ise locator + ZIP64 EOCD okunur.
async function readDirectoryInfo(file) {
    const eocd = await findEocd(file);
    let totalEntries = eocd.totalEntries;
    let cdSize = eocd.cdSize;
    let cdOffset = eocd.cdOffset;

    const zip64 = totalEntries === 0xffff
        || cdSize === ZIP64_MARKER
        || cdOffset === ZIP64_MARKER;

    if (zip64) {
        if (eocd.absolute < 20) {
            throw fail('READ');
        }
        const locator = await readView(file, eocd.absolute - 20, 20);
        if (locator.getUint32(0, true) !== SIG_ZIP64_LOCATOR) {
            throw fail('READ');
        }
        const record = await readView(file, readU64(locator, 8), 56);
        if (record.getUint32(0, true) !== SIG_ZIP64_EOCD) {
            throw fail('READ');
        }
        totalEntries = readU64(record, 32);
        cdSize = readU64(record, 40);
        cdOffset = readU64(record, 48);
    }

    if (cdOffset + cdSize > file.size) {
        throw fail('READ');
    }
    return { totalEntries, cdSize, cdOffset };
}

function decodeName(view, start, length) {
    const bytes = new Uint8Array(view.buffer, view.byteOffset + start, length);
    return utf8.decode(bytes);
}

function classifyEntry(name) {
    const match = NEEDED_RE.exec(name);
    if (!match) {
        return null;
    }
    const key = match[1].toLowerCase();
    if (key === 'like') {
        return 'likes';
    }
    if (key === 'account') {
        return 'account';
    }
    if (key === 'follower' || key === 'followers') {
        return 'follower';
    }
    if (key === 'following') {
        return 'following';
    }
    if (key.indexOf('note') === 0) {
        return 'notes';
    }
    return 'tweets';
}

function readZip64Extra(view, start, length, entry) {
    const end = start + length;
    let pos = start;
    while (pos + 4 <= end) {
        const id = view.getUint16(pos, true);
        const size = view.getUint16(pos + 2, true);
        if (id === 0x0001) {
            let cursor = pos + 4;
            const limit = Math.min(cursor + size, end);
            if (entry.uncompressedSize === ZIP64_MARKER && cursor + 8 <= limit) {
                entry.uncompressedSize = readU64(view, cursor);
                cursor += 8;
            }
            if (entry.compressedSize === ZIP64_MARKER && cursor + 8 <= limit) {
                entry.compressedSize = readU64(view, cursor);
                cursor += 8;
            }
            if (entry.localOffset === ZIP64_MARKER && cursor + 8 <= limit) {
                entry.localOffset = readU64(view, cursor);
            }
            return;
        }
        pos += 4 + size;
    }
}

async function readNeededEntries(file) {
    const info = await readDirectoryInfo(file);
    const view = await readView(file, info.cdOffset, info.cdSize);
    const entries = [];
    let pos = 0;
    let fileCount = 0;

    while (pos + 46 <= info.cdSize) {
        if (view.getUint32(pos, true) !== SIG_CENTRAL) {
            break;
        }
        const nameLength = view.getUint16(pos + 28, true);
        const extraLength = view.getUint16(pos + 30, true);
        const commentLength = view.getUint16(pos + 32, true);
        const nameStart = pos + 46;
        const extraStart = nameStart + nameLength;
        const next = extraStart + extraLength + commentLength;
        if (next > info.cdSize) {
            break;
        }

        const entry = {
            flags: view.getUint16(pos + 8, true),
            method: view.getUint16(pos + 10, true),
            compressedSize: view.getUint32(pos + 20, true),
            uncompressedSize: view.getUint32(pos + 24, true),
            localOffset: view.getUint32(pos + 42, true)
        };
        if (entry.compressedSize === ZIP64_MARKER
            || entry.uncompressedSize === ZIP64_MARKER
            || entry.localOffset === ZIP64_MARKER) {
            readZip64Extra(view, extraStart, extraLength, entry);
        }

        const name = decodeName(view, nameStart, nameLength);
        if (!name.endsWith('/')) {
            fileCount++;
        }
        const kind = classifyEntry(name);
        if (kind) {
            entry.kind = kind;
            entries.push(entry);
        }
        pos = next;
    }

    return { entries, files: fileCount };
}

async function openEntry(file, entry) {
    if (entry.flags & 0x1) {
        throw fail('ENCRYPTED');
    }
    if (entry.method !== 0 && entry.method !== 8) {
        throw fail('UNSUPPORTED');
    }
    const header = await readView(file, entry.localOffset, 30);
    if (header.getUint32(0, true) !== SIG_LOCAL) {
        throw fail('READ');
    }
    if (header.getUint16(6, true) & 0x1) {
        throw fail('ENCRYPTED');
    }
    const nameLength = header.getUint16(26, true);
    const extraLength = header.getUint16(28, true);
    const dataStart = entry.localOffset + 30 + nameLength + extraLength;
    const dataEnd = dataStart + entry.compressedSize;
    if (dataEnd > file.size) {
        throw fail('READ');
    }
    return file.slice(dataStart, dataEnd);
}

// --- Streaming JSON ---

/*
 * Dosyanın tamamı JSON.parse edilmez. Önek ilk '[' karakterine kadar atılır;
 * üst seviye her {...} objesi tamamlandığında tek tek parse edilir. Durum
 * (string/escape/derinlik) chunk sınırlarında korunur.
 */
function createArrayScanner(onObject) {
    let started = false;
    let inString = false;
    let escaped = false;
    let depth = 0;
    let runStart = 0;
    let parts = [];

    function feed(text) {
        let pos = 0;
        if (!started) {
            const bracket = text.indexOf('[');
            if (bracket === -1) {
                return;
            }
            started = true;
            pos = bracket + 1;
        }

        for (; pos < text.length; pos++) {
            const code = text.charCodeAt(pos);
            if (inString) {
                if (escaped) {
                    escaped = false;
                } else if (code === 92) {
                    escaped = true;
                } else if (code === 34) {
                    inString = false;
                }
                continue;
            }
            if (code === 34) {
                inString = true;
            } else if (code === 123) {
                if (depth === 0) {
                    runStart = pos;
                    parts = [];
                }
                depth++;
            } else if (code === 125 && depth > 0) {
                depth--;
                if (depth === 0) {
                    parts.push(text.slice(runStart, pos + 1));
                    const source = parts.join('');
                    parts = [];
                    runStart = pos + 1;
                    onObject(source);
                }
            }
        }

        if (depth > 0) {
            parts.push(text.slice(runStart));
            runStart = 0;
        } else {
            runStart = 0;
        }
    }

    return { feed };
}

async function streamEntry(file, entry, onObject, onBytes) {
    const blob = await openEntry(file, entry);
    let stream;
    if (entry.method === 8) {
        if (typeof DecompressionStream === 'undefined') {
            throw fail('UNSUPPORTED');
        }
        let decompressor;
        try {
            decompressor = new DecompressionStream('deflate-raw');
        } catch (error) {
            throw fail('UNSUPPORTED');
        }
        stream = blob.stream().pipeThrough(decompressor);
    } else {
        stream = blob.stream();
    }

    const reader = stream.getReader();
    const decoder = new TextDecoder('utf-8');
    const scanner = createArrayScanner(function (source) {
        let object;
        try {
            object = JSON.parse(source);
        } catch (error) {
            throw fail('PARSE');
        }
        onObject(object);
    });

    for (;;) {
        let chunk;
        try {
            chunk = await reader.read();
        } catch (error) {
            throw fail('READ');
        }
        if (chunk.done) {
            break;
        }
        onBytes(chunk.value.length);
        scanner.feed(decoder.decode(chunk.value, { stream: true }));
    }
    scanner.feed(decoder.decode());
}

function createProgress() {
    let lastTime = 0;
    let lastPhase = '';
    let lastPercent = -1;
    let lastDetail = '';

    return function report(phase, percent, detail, force) {
        const now = Date.now();
        const rounded = Math.round(percent * 10) / 10;
        if (phase === lastPhase && rounded === lastPercent && detail === lastDetail) {
            return;
        }
        if (!force && phase === lastPhase && now - lastTime < 200) {
            return;
        }
        lastTime = now;
        lastPhase = phase;
        lastPercent = rounded;
        lastDetail = detail;
        self.postMessage({
            type: 'progress',
            phase,
            percent: Math.max(0, Math.min(100, rounded)),
            detail
        });
    };
}

// --- Metin ---

function cleanText(value) {
    if (typeof value !== 'string') {
        return '';
    }
    let text = value.replace(/(?:\s*https?:\/\/t\.co\/[A-Za-z0-9]+)+\s*$/i, '');
    text = text
        .replace(/&#(x?)([0-9a-f]+);/gi, function (match, hex, digits) {
            const code = parseInt(digits, hex ? 16 : 10);
            return code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : match;
        })
        .replace(/&nbsp;/gi, ' ')
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"')
        .replace(/&#39;/g, "'")
        .replace(/&amp;/g, '&');
    return text.replace(/\s+/g, ' ').trim();
}

function eachHashtag(text, callback) {
    HASHTAG_RE.lastIndex = 0;
    let match;
    while ((match = HASHTAG_RE.exec(text)) !== null) {
        callback(match[1]);
    }
}

function eachMention(text, callback) {
    MENTION_RE.lastIndex = 0;
    let match;
    while ((match = MENTION_RE.exec(text)) !== null) {
        callback(match[2]);
    }
}

function bumpWord(map, key) {
    const item = map.get(key);
    if (item) {
        item.count++;
        return;
    }
    // shortcut: 20k unique words per year; enough for personal archives and a
    // hard cap for very large ones. Upgrade to a heavy-hitter sketch if needed.
    if (map.size < MAX_WORDS) {
        map.set(key, { word: key, count: 1 });
    }
}

function countWords(text, bucket) {
    const plain = text
        .replace(/https?:\/\/\S+/gi, ' ')
        .replace(/\bwww\.\S+/gi, ' ')
        .replace(/\S+@\S+/g, ' ');
    WORD_RE.lastIndex = 0;
    let match;
    while ((match = WORD_RE.exec(plain)) !== null) {
        const stem = match[0].split(/['’]/)[0];
        if (stem.length < 3) continue;
        const key = stem.toLocaleLowerCase('tr');
        if (STOP_WORDS.has(key)) continue;
        bumpWord(bucket.words, key);
    }
}

function pad2(value) {
    return value < 10 ? '0' + value : String(value);
}

function localDateKey(date) {
    return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
}

function parseCreatedAt(value) {
    if (typeof value !== 'string' || value === '') {
        return null;
    }
    const match = /^[A-Za-z]{3} ([A-Za-z]{3}) (\d{1,2}) (\d{2}):(\d{2}):(\d{2}) ([+-])(\d{2})(\d{2}) (\d{4})$/.exec(value.trim());
    if (match) {
        const month = MONTHS[match[1].toLowerCase()];
        if (month !== undefined) {
            const offset = (Number(match[7]) * 60 + Number(match[8])) * 60000 * (match[6] === '-' ? -1 : 1);
            const timestamp = Date.UTC(
                Number(match[9]), month, Number(match[2]),
                Number(match[3]), Number(match[4]), Number(match[5])
            ) - offset;
            const date = new Date(timestamp);
            if (!Number.isNaN(date.getTime())) {
                return date;
            }
        }
    }
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? null : new Date(parsed);
}

function hasValue(value) {
    return value !== null && value !== undefined && value !== '' && value !== '0' && value !== 0;
}

function isReply(tweet) {
    return hasValue(tweet.in_reply_to_status_id_str)
        || hasValue(tweet.in_reply_to_status_id)
        || hasValue(tweet.in_reply_to_screen_name);
}

function twitterId(value) {
    // A numeric snowflake can already have lost precision during JSON.parse.
    if (typeof value === 'number' && Number.isSafeInteger(value) && value > 0) {
        return String(value);
    }
    return typeof value === 'string' && /^[1-9]\d{0,19}$/.test(value) ? value : '';
}

function bumpCount(map, key, property, display) {
    let item = map.get(key);
    if (!item) {
        item = {};
        item[property] = display === undefined ? key : display;
        item.count = 0;
        map.set(key, item);
    }
    item.count++;
}

function topList(map, limit, property) {
    const items = Array.from(map.values());
    items.sort(function (a, b) {
        if (b.count !== a.count) {
            return b.count - a.count;
        }
        return String(a[property]).toLowerCase() < String(b[property]).toLowerCase() ? -1 : 1;
    });
    return items.slice(0, limit);
}

function dayTimestamp(key) {
    const parts = key.split('-');
    return Date.UTC(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
}

function longestStreak(days) {
    if (days.length === 0) {
        return 0;
    }
    let best = 1;
    let run = 1;
    for (let i = 1; i < days.length; i++) {
        if (dayTimestamp(days[i]) - dayTimestamp(days[i - 1]) === DAY_MS) {
            run++;
        } else {
            run = 1;
        }
        if (run > best) {
            best = run;
        }
    }
    return best;
}

// --- İstatistik ---

function getYearBucket(state, year) {
    let bucket = state.years.get(year);
    if (!bucket) {
        bucket = {
            year,
            posts: 0,
            replies: 0,
            retweets: 0,
            months: new Array(12).fill(0),
            weekdays: new Array(7).fill(0),
            hours: new Array(24).fill(0),
            days: new Map(),
            rankedTweets: { likes: [], retweets: [] },
            hashtags: new Map(),
            mentions: new Map(),
            words: new Map(),
            mutuals: new Map()
        };
        state.years.set(year, bucket);
    }
    return bucket;
}

async function readMutualIds(file, entries, onBytes) {
    const following = new Set();
    const mutuals = new Set();
    for (const entry of entries) {
        await streamEntry(file, entry, function (object) {
            const item = object && object[entry.kind];
            const id = twitterId(item && item.accountId);
            if (entry.kind === 'following') {
                if (id) following.add(id);
            } else if (following.has(id)) {
                mutuals.add(id);
            }
        }, onBytes);
    }
    return mutuals;
}

function readAccount(object, state) {
    const account = object && object.account;
    if (!account) {
        return;
    }
    // trim önce: " @user " gibi değerde baştaki @ kalmasın
    const handle = String(account.username || '').trim().replace(/^@/, '');
    const name = String(account.displayName || account.accountDisplayName || '').trim();
    const createdAt = account.createdAt ? String(account.createdAt) : null;
    if (!handle && !name && !createdAt) {
        return;
    }
    // handle yoksa da createdAt/ad korunur; arayüz handle'ı zaten kontrol ediyor
    state.account = { handle, name, createdAt };
}

function collectNote(object, notes) {
    const note = object && object.noteTweet;
    if (!note) {
        return;
    }
    const id = note.noteTweetId || note.id;
    if (!id) {
        return;
    }
    let text = '';
    if (note.core && typeof note.core.text === 'string') {
        text = note.core.text;
    } else if (note.noteTweetResults && note.noteTweetResults.result
        && typeof note.noteTweetResults.result.text === 'string') {
        text = note.noteTweetResults.result.text;
    } else if (typeof note.fullText === 'string') {
        text = note.fullText;
    } else if (typeof note.text === 'string') {
        text = note.text;
    }
    if (text) {
        notes.set(String(id), text);
    }
}

function countMutualInteractions(tweet, tweetEntities, createdAt, day, bucket, state) {
    const hits = new Map();
    function addHit(id, screenName) {
        if (!state.mutuals.has(id)) return;
        const handle = typeof screenName === 'string' ? screenName.replace(/^@/, '') : '';
        if (/^[A-Za-z0-9_]{1,15}$/.test(handle)) {
            hits.set(id, handle.toLowerCase());
        } else if (!hits.has(id)) {
            hits.set(id, '');
        }
    }

    if (tweetEntities && Array.isArray(tweetEntities.user_mentions)) {
        for (const mention of tweetEntities.user_mentions) {
            if (mention) {
                addHit(twitterId(mention.id_str ?? mention.id), mention.screen_name);
            }
        }
    }
    addHit(twitterId(tweet.in_reply_to_user_id_str ?? tweet.in_reply_to_user_id), tweet.in_reply_to_screen_name);

    const timestamp = createdAt.getTime();
    for (const [id, handle] of hits) {
        let history = state.mutualHistory.get(id);
        if (!history) {
            history = { firstSeen: day, years: 0 };
            state.mutualHistory.set(id, history);
        }
        if (day < history.firstSeen) history.firstSeen = day;

        let item = bucket.mutuals.get(id);
        if (!item) {
            item = { handle: '', count: 0, timestamp: -Infinity, history };
            bucket.mutuals.set(id, item);
            history.years++;
        }
        item.count++;
        if (handle && timestamp >= item.timestamp) {
            item.handle = handle;
            item.timestamp = timestamp;
        }
    }
}

function isLatestEdit(tweet, id) {
    const edit = tweet.edit_info;
    const editIds = (edit?.initial ?? edit?.edit?.editControlInitial)?.editTweetIds;
    const latestId = Array.isArray(editIds) ? twitterId(editIds.at(-1)) : '';
    return !latestId || !id || latestId === id;
}

function compareRankedTweets(a, b, metric) {
    return b[metric] - a[metric] || b.timestamp - a.timestamp || a.id.localeCompare(b.id);
}

function rankTweet(list, candidate, metric) {
    if (candidate[metric] <= 0) return;
    const duplicate = candidate.id ? list.findIndex(function (tweet) { return tweet.id === candidate.id; }) : -1;
    if (duplicate !== -1) {
        if (compareRankedTweets(candidate, list[duplicate], metric) >= 0) return;
        list.splice(duplicate, 1);
    }
    if (list.length === TOP_TWEETS && compareRankedTweets(candidate, list.at(-1), metric) >= 0) return;
    list.push(candidate);
    list.sort(function (a, b) { return compareRankedTweets(a, b, metric); });
    if (list.length > TOP_TWEETS) list.pop();
}

function engagementCount(value) {
    if (typeof value !== 'number' && typeof value !== 'string') return 0;
    const count = Number(value);
    return Number.isSafeInteger(count) && count > 0 ? count : 0;
}

function countTweet(object, state) {
    const tweet = object && object.tweet;
    if (!tweet) {
        return;
    }
    const createdAt = parseCreatedAt(tweet.created_at);
    if (!createdAt) {
        return;
    }

    state.tweets++;

    const id = tweet.id_str || tweet.id || '';
    if (!isLatestEdit(tweet, twitterId(id))) {
        return;
    }
    const noteText = id ? state.notes.get(String(id)) : '';
    if (noteText) {
        state.notes.delete(String(id));
    }
    const originalText = tweet.full_text || tweet.text || '';
    const rawText = noteText || originalText;
    const retweet = tweet.retweeted === true || originalText.indexOf('RT @') === 0;

    const bucket = getYearBucket(state, createdAt.getFullYear());
    if (retweet) {
        bucket.retweets++;
        return;
    }

    bucket.posts++;
    bucket.months[createdAt.getMonth()]++;
    bucket.weekdays[(createdAt.getDay() + 6) % 7]++;
    bucket.hours[createdAt.getHours()]++;
    const day = localDateKey(createdAt);
    bucket.days.set(day, (bucket.days.get(day) || 0) + 1);

    if (isReply(tweet)) {
        bucket.replies++;
    }

    const text = cleanText(rawText);
    const likes = engagementCount(tweet.favorite_count);
    const retweets = engagementCount(tweet.retweet_count);
    if (likes || retweets) {
        const candidate = { text, likes, retweets, date: day, id: twitterId(id), timestamp: createdAt.getTime() };
        rankTweet(bucket.rankedTweets.likes, candidate, 'likes');
        rankTweet(bucket.rankedTweets.retweets, candidate, 'retweets');
    }

    const tweetEntities = tweet.entities && typeof tweet.entities === 'object' ? tweet.entities : null;
    // Note tweet metni kısaltılmış tweet'in entities'ini taşımaz; onda regex kullan.
    const entities = noteText ? null : tweetEntities;

    if (entities && Array.isArray(entities.hashtags)) {
        entities.hashtags.forEach(function (item) {
            const tag = item && typeof item.text === 'string' ? item.text.trim() : '';
            if (tag) {
                bumpCount(bucket.hashtags, tag.toLocaleLowerCase('tr'), 'tag', tag);
            }
        });
    } else if (text) {
        eachHashtag(text, function (tag) {
            bumpCount(bucket.hashtags, tag.toLocaleLowerCase('tr'), 'tag', tag);
        });
    }

    if (entities && Array.isArray(entities.user_mentions)) {
        entities.user_mentions.forEach(function (item) {
            const handle = item && typeof item.screen_name === 'string'
                ? item.screen_name.replace(/^@/, '').toLowerCase()
                : '';
            if (handle) {
                bumpCount(bucket.mentions, handle, 'handle', handle);
            }
        });
    } else if (text) {
        eachMention(text, function (handle) {
            const key = handle.toLowerCase();
            bumpCount(bucket.mentions, key, 'handle', key);
        });
    }

    if (state.mutuals.size) {
        countMutualInteractions(tweet, tweetEntities, createdAt, day, bucket, state);
    }

    if (text) {
        countWords(text, bucket);
    }
}

function likeHandle(like) {
    const url = typeof like.expandedUrl === 'string' ? like.expandedUrl : '';
    const match = STATUS_URL_RE.exec(url);
    return match ? match[1].toLowerCase() : '';
}

function countLike(object, state) {
    const like = object && object.like;
    if (!like || !like.tweetId) {
        return;
    }
    const id = String(like.tweetId);
    if (state.likeIds.has(id)) {
        return;
    }
    state.likeIds.add(id);

    const handle = likeHandle(like);
    if (handle) {
        bumpCount(state.likeAccounts, handle, 'handle', handle);
    }
}

function finalizeYear(bucket) {
    const days = Array.from(bucket.days.keys()).sort();
    let peakDay = null;
    for (const date of days) {
        const count = bucket.days.get(date);
        if (!peakDay || count > peakDay.count) {
            peakDay = { date, count, tied: false };
        } else if (count === peakDay.count) {
            peakDay.tied = true;
        }
    }
    for (const [id, item] of bucket.mutuals) {
        if (!item.handle) bucket.mutuals.delete(id);
    }
    return {
        year: bucket.year,
        posts: bucket.posts,
        replies: bucket.replies,
        retweets: bucket.retweets,
        months: bucket.months,
        weekdays: bucket.weekdays,
        hours: bucket.hours,
        activeDays: days,
        streak: longestStreak(days),
        peakDay,
        rankedTweets: bucket.rankedTweets,
        hashtags: topList(bucket.hashtags, 5, 'tag'),
        mentions: topList(bucket.mentions, 5, 'handle'),
        words: topList(bucket.words, 5, 'word'),
        mutuals: topList(bucket.mutuals, 5, 'handle').map(function (item) {
            return { handle: item.handle, count: item.count, ...item.history };
        })
    };
}

// --- Akış ---

async function parseArchive(file) {
    await assertZip(file);

    const progress = createProgress();
    progress('reading', 0, '0 KB okundu', true);

    const directory = await readNeededEntries(file);
    const entries = directory.entries.filter(function (entry) {
        return Object.hasOwn(ENTRY_ORDER, entry.kind);
    });

    const hasTweets = entries.some(function (entry) { return entry.kind === 'tweets'; });
    if (!hasTweets
        && !entries.some(function (entry) { return entry.kind === 'likes'; })) {
        throw fail('NO_TWEETS');
    }
    for (const entry of entries) {
        if (entry.flags & 0x1) {
            throw fail('ENCRYPTED');
        }
        if (entry.method !== 0 && entry.method !== 8) {
            throw fail('UNSUPPORTED');
        }
        if (entry.method === 8 && typeof DecompressionStream === 'undefined') {
            throw fail('UNSUPPORTED');
        }
    }

    const following = directory.entries.filter(function (entry) { return entry.kind === 'following'; });
    const followers = directory.entries.filter(function (entry) { return entry.kind === 'follower'; });
    const followEntries = hasTweets && following.length && followers.length ? following.concat(followers) : [];
    const totalBytes = entries.concat(followEntries).reduce(function (sum, entry) {
        return sum + entry.uncompressedSize;
    }, 0);

    entries.sort(function (a, b) {
        return ENTRY_ORDER[a.kind] - ENTRY_ORDER[b.kind];
    });

    const state = {
        account: null,
        notes: new Map(),
        years: new Map(),
        tweets: 0,
        likeIds: new Set(),
        likeAccounts: new Map(),
        mutuals: new Set(),
        mutualHistory: new Map()
    };
    const handlers = {
        account: function (object) { readAccount(object, state); },
        notes: function (object) { collectNote(object, state.notes); },
        tweets: function (object) { countTweet(object, state); },
        likes: function (object) { countLike(object, state); }
    };

    let processed = 0;
    let phase = 'tweets';
    function onBytes(bytes) {
        processed += bytes;
        const percent = totalBytes > 0 ? (processed / totalBytes) * 100 : 0;
        progress(phase, percent, formatBytes(processed));
    }
    if (followEntries.length) {
        phase = 'follows';
        try {
            state.mutuals = await readMutualIds(file, followEntries, onBytes);
        } catch (error) {
            // Takip listeleri okunamasa da gönderi özeti çalışır.
        }
    }
    for (const entry of entries) {
        phase = entry.kind === 'likes' ? 'likes' : 'tweets';
        await streamEntry(file, entry, handlers[entry.kind], onBytes);
    }

    if (state.tweets === 0 && state.likeIds.size === 0) {
        throw fail('EMPTY');
    }

    progress(phase, 100, formatBytes(processed), true);

    const years = Array.from(state.years.values()).map(finalizeYear);
    years.sort(function (a, b) { return b.year - a.year; });
    const rankedTweets = { likes: [], retweets: [] };
    for (const year of years) {
        for (const metric of ['likes', 'retweets']) {
            for (const tweet of year.rankedTweets[metric]) {
                rankTweet(rankedTweets[metric], tweet, metric);
            }
        }
    }

    return {
        account: state.account,
        years,
        rankedTweets,
        likes: {
            total: state.likeIds.size,
            topAccounts: topList(state.likeAccounts, 5, 'handle')
        },
        totals: {
            posts: years.reduce(function (sum, year) { return sum + year.posts; }, 0),
            retweets: years.reduce(function (sum, year) { return sum + year.retweets; }, 0),
            years: years.length
        },
        archive: {
            files: directory.files,
            bytes: file.size
        }
    };
}

function errorCode(error) {
    return error && typeof error.code === 'string' ? error.code : 'READ';
}

self.onmessage = async function (event) {
    const message = event && event.data;
    if (!message || message.type !== 'parse') {
        return;
    }
    try {
        const stats = await parseArchive(message.file);
        self.postMessage({ type: 'done', stats });
    } catch (error) {
        self.postMessage({ type: 'error', code: errorCode(error) });
    }
};
