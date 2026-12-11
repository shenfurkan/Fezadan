'use strict';

(() => {
  /* ------------------------------------------------------------------ */
  /* Constants                                                          */
  /* ------------------------------------------------------------------ */

  const MONTHS = ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'];
  const WEEKDAYS = ['Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt', 'Paz'];
  const WEEKDAYS_LONG = ['Pazartesi', 'Salı', 'Çarşamba', 'Perşembe', 'Cuma', 'Cumartesi', 'Pazar'];

  const NUMBER = new Intl.NumberFormat('tr-TR');
  const AVERAGE = new Intl.NumberFormat('tr-TR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
  const DATE = new Intl.DateTimeFormat('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' });
  const CARD_DATE = new Intl.DateTimeFormat('tr-TR', { day: 'numeric', month: 'short' });
  const LIST = 'ListFormat' in Intl
    ? new Intl.ListFormat('tr-TR', { type: 'conjunction' })
    : { format: (items) => items.join(', ') };

  const PHASES = {
    reading: 'Arşiv okunuyor…',
    follows: 'Takip listeleri eşleştiriliyor…',
    tweets: 'Gönderiler işleniyor…',
    likes: 'Beğeniler sayılıyor…',
  };

  const ERRORS = {
    NOT_ZIP: {
      title: 'Bu dosya bir ZIP arşivi değil.',
      text: 'Twitter arşivini ZIP olarak indirip tekrar dene.',
    },
    NO_TWEETS: {
      title: 'Arşivde gönderi dosyası bulunamadı.',
      text: 'Doğru arşivi seçtiğinden emin ol.',
    },
    ENCRYPTED: {
      title: 'Arşiv şifreli görünüyor.',
      text: 'Bu sürüm şifreli arşivleri açamıyor. Şifresiz arşivi indirip dene.',
    },
    UNSUPPORTED: {
      title: 'Tarayıcın bu arşivi açamıyor.',
      text: 'Chrome, Edge, Firefox veya Safari’nin güncel sürümünü dene.',
    },
    PARSE: {
      title: 'Arşiv okunamadı.',
      text: 'Dosya bozuk olabilir. Arşivi yeniden indirip dene.',
    },
    READ: {
      title: 'Arşiv okunamadı.',
      text: 'Dosya bozuk olabilir. Arşivi yeniden indirip dene.',
    },
    EMPTY: {
      title: 'Arşivde veri bulunamadı.',
      text: 'Ne gönderi ne de beğeni bulabildik. Arşivi yeniden indirip dene.',
    },
  };

  const SCENE_LABELS = {
    cover: 'Kapak',
    total: 'Toplam',
    months: 'Aylar',
    weekday: 'Günler ve saatler',
    calendar: 'Takvim',
    topLiked: 'Yılın Tweetleri',
    tags: 'Etiketler ve hesaplar',
    words: 'Kelimeler',
    mutuals: 'Karşılıklı takip',
    likes: 'Beğeniler',
    privacy: 'Gizlilik',
    final: 'Paylaşım',
  };

  const CARD = {
    story: { width: 1080, height: 1920, ratio: '9x16' },
    wide: { width: 1600, height: 900, ratio: '16x9' },
    ink: '#050506',
    paper: '#F4F1EA',
  };
  const RANK_METRICS = {
    likes: { button: 'Beğeni', title: 'En çok beğenilen', unit: 'beğeni' },
    retweets: { button: 'RT', title: 'En çok RT alan', unit: 'RT' },
  };

  const X_LOGO = 'assets/img/x-logo.svg';
  const CARD_BRAND = 'assets/img/fezadan-logo-320.webp';

  const REDUCED_MOTION = window.matchMedia('(prefers-reduced-motion: reduce)');

  /* ------------------------------------------------------------------ */
  /* DOM                                                                */
  /* ------------------------------------------------------------------ */

  const byId = (id) => document.getElementById(id);

  const landing = byId('landing');
  const fileInput = byId('file-input');
  const drop = byId('drop');
  const loading = byId('loading');
  const progress = byId('progress');
  const progressFill = byId('progress-fill');
  const loadingPhase = byId('loading-phase');
  const loadingDetail = byId('loading-detail');
  const cancelArchive = byId('cancel-archive');
  const errorPanel = byId('error');
  const errorTitle = byId('error-title');
  const errorText = byId('error-text');
  const errorRetry = byId('error-retry');
  const story = byId('story');
  const yearChips = byId('year-chips');
  const storyClose = byId('story-close');
  const sceneTrack = byId('scene-track');
  const prevScene = byId('prev-scene');
  const nextScene = byId('next-scene');
  const sceneCount = byId('scene-count');
  const storyProgressFill = byId('story-progress-fill');
  const sceneLive = byId('scene-live');

  const workerMeta = document.querySelector('meta[name="wrapped-worker"]');
  const WORKER_URL = workerMeta ? workerMeta.content : '';
  const WORKER_PATH = new URL('assets/js/wrapped-worker.js', window.location.href).pathname;

  function validateWorkerUrl(value) {
    const url = new URL(value, document.baseURI);
    if (url.origin !== window.location.origin || url.pathname !== WORKER_PATH) {
      throw new TypeError('Unexpected worker URL');
    }
    return url.href;
  }

  const WORKER_POLICY = (() => {
    if (!window.trustedTypes || typeof window.trustedTypes.createPolicy !== 'function') return null;
    try {
      return window.trustedTypes.createPolicy('wrapped-worker', {
        createScriptURL: validateWorkerUrl,
      });
    } catch (error) {
      return null;
    }
  })();

  /* ------------------------------------------------------------------ */
  /* State                                                              */
  /* ------------------------------------------------------------------ */

  let worker = null;
  let stats = null;
  let activeYear = null;
  let sceneList = [];
  let current = -1;
  let requestedScene = null;
  let sceneFrame = 0;
  let showHandle = false;
  let shareQuote = false;
  let rankMetric = 'likes';
  let rankAllTime = false;
  const shareUrls = new Set();

  /* ------------------------------------------------------------------ */
  /* Small helpers                                                      */
  /* ------------------------------------------------------------------ */

  function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function numbers(value, length) {
    const out = new Array(length).fill(0);
    if (Array.isArray(value)) {
      for (let i = 0; i < length; i += 1) out[i] = Number(value[i]) || 0;
    }
    return out;
  }

  function pad2(value) {
    return String(value).padStart(2, '0');
  }

  function daysInYear(year) {
    return new Date(year, 1, 29).getMonth() === 1 ? 366 : 365;
  }

  function daysElapsed(year) {
    const now = new Date();
    if (year !== now.getFullYear()) return daysInYear(year);
    const start = Date.UTC(year, 0, 1);
    const today = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
    return Math.max(1, Math.round((today - start) / 86400000) + 1);
  }

  function monthLong(year, index) {
    return new Intl.DateTimeFormat('tr-TR', { month: 'long' }).format(new Date(year, index, 1));
  }

  function formatDate(value, formatter = DATE) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
    if (!match) return '';
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    return Number.isNaN(date.getTime()) ? '' : formatter.format(date);
  }

  function parseCreatedAt(value) {
    if (typeof value !== 'string' || !value) return null;
    const date = new Date(value.includes('T') ? value : value.replace(' ', 'T'));
    return Number.isNaN(date.getTime()) ? null : date;
  }

  function shorten(text, limit) {
    const clean = String(text || '').replace(/\s+/g, ' ').trim();
    const chars = Array.from(clean);
    if (chars.length <= limit) return clean;
    const cut = chars.slice(0, limit - 1).join('');
    return `${cut.replace(/\s+\S*$/, '')}…`;
  }

  function hourRange(hour) {
    return `${pad2(hour)}:00–${pad2((hour + 1) % 24)}:00`;
  }

  function showScreen(screen) {
    landing.hidden = screen !== landing;
    loading.hidden = screen !== loading;
    errorPanel.hidden = screen !== errorPanel;
    story.hidden = screen !== story;
  }

  /* ------------------------------------------------------------------ */
  /* Worker lifecycle                                                   */
  /* ------------------------------------------------------------------ */

  function stopWorker() {
    if (!worker) return;
    worker.onmessage = null;
    worker.onerror = null;
    worker.terminate();
    worker = null;
  }

  function resetProgress() {
    progressFill.style.width = '0%';
    progress.setAttribute('aria-valuenow', '0');
    loadingPhase.textContent = 'Arşiv açılıyor…';
    loadingDetail.textContent = '';
  }

  function renderProgress(message) {
    const percent = Math.max(0, Math.min(100, Number(message.percent) || 0));
    progressFill.style.width = `${percent}%`;
    progress.setAttribute('aria-valuenow', String(Math.round(percent)));
    loadingPhase.textContent = PHASES[message.phase] || 'Arşiv okunuyor…';
    loadingDetail.textContent = typeof message.detail === 'string' ? message.detail : '';
  }

  function fail(code) {
    stopWorker();
    const copy = ERRORS[code] || ERRORS.PARSE;
    errorTitle.textContent = copy.title;
    errorText.textContent = copy.text;
    showScreen(errorPanel);
    window.scrollTo(0, 0);
    errorRetry.focus({ preventScroll: true });
  }

  function normalizeStats(raw) {
    const likes = raw.likes && typeof raw.likes === 'object' ? raw.likes : {};
    const totals = raw.totals && typeof raw.totals === 'object' ? raw.totals : {};
    const archive = raw.archive && typeof raw.archive === 'object' ? raw.archive : {};

    return {
      account: raw.account && typeof raw.account === 'object' ? raw.account : null,
      years: Array.isArray(raw.years) ? raw.years.filter((year) => year && typeof year === 'object') : [],
      rankedTweets: raw.rankedTweets,
      likes: {
        total: Number(likes.total) || 0,
        topAccounts: Array.isArray(likes.topAccounts) ? likes.topAccounts : [],
      },
      totals: {
        posts: Number(totals.posts) || 0,
        retweets: Number(totals.retweets) || 0,
        years: Number(totals.years) || 0,
      },
      archive: {
        files: Number(archive.files) || 0,
        bytes: Number(archive.bytes) || 0,
      },
    };
  }

  function onWorkerMessage(event) {
    const message = event.data;
    if (!message || typeof message !== 'object') return;

    if (message.type === 'progress') {
      renderProgress(message);
      return;
    }

    if (message.type === 'done') {
      if (!message.stats || typeof message.stats !== 'object') {
        fail('PARSE');
        return;
      }

      stats = normalizeStats(message.stats);
      if (stats.years.length === 0 && stats.likes.total <= 0) {
        fail('EMPTY');
        return;
      }

      stopWorker();
      renderChips();
      buildScenes();
      showScreen(story);
      requestAnimationFrame(() => {
        sceneTrack.scrollTop = 0;
        setCurrent(0);
        sceneTrack.focus({ preventScroll: true });
      });
      return;
    }

    if (message.type === 'error') {
      fail(typeof message.code === 'string' ? message.code : 'PARSE');
    }
  }

  function startParse(file) {
    if (!file) return;

    if (!/\.zip$/i.test(file.name || '') || file.size <= 0) {
      fail('NOT_ZIP');
      return;
    }

    clearResults();
    showScreen(loading);
    cancelArchive.focus({ preventScroll: true });

    if (!WORKER_URL) {
      fail('UNSUPPORTED');
      return;
    }

    try {
      const src = WORKER_POLICY ? WORKER_POLICY.createScriptURL(WORKER_URL) : validateWorkerUrl(WORKER_URL);
      worker = new Worker(src);
    } catch (error) {
      fail('UNSUPPORTED');
      return;
    }

    worker.onmessage = onWorkerMessage;
    worker.onerror = (event) => {
      if (event && typeof event.preventDefault === 'function') event.preventDefault();
      fail('PARSE');
    };

    try {
      worker.postMessage({ type: 'parse', file });
    } catch (error) {
      fail('PARSE');
    }
  }

  /* ------------------------------------------------------------------ */
  /* Years and scene assembly                                           */
  /* ------------------------------------------------------------------ */

  function usableYears() {
    return (stats ? stats.years : [])
      .filter((year) => year && Number.isFinite(Number(year.year))
        && (Number(year.posts) > 0 || Number(year.retweets) > 0))
      .slice()
      .sort((a, b) => Number(b.year) - Number(a.year));
  }

  function getYearData() {
    if (!stats || activeYear === null) return null;
    return stats.years.find((year) => Number(year.year) === activeYear) || null;
  }

  function renderChips() {
    const chips = [];
    const years = usableYears();
    const now = new Date().getFullYear();

    activeYear = years.some((year) => Number(year.year) === now)
      ? now
      : years.length
        ? Number(years[0].year)
        : null;

    yearChips.replaceChildren();

    years.forEach((year) => {
      const value = Number(year.year);
      const button = el('button', value === activeYear ? 'year-chip is-active' : 'year-chip', String(value));
      button.type = 'button';
      button.setAttribute('aria-pressed', String(value === activeYear));
      button.addEventListener('click', () => {
        if (value === activeYear) return;
        activeYear = value;
        Array.from(yearChips.children).forEach((chip) => {
          const pressed = Number(chip.dataset.year) === value;
          chip.classList.toggle('is-active', pressed);
          chip.setAttribute('aria-pressed', String(pressed));
        });
        buildScenes();
      });
      button.dataset.year = String(value);
      chips.push(button);
    });

    yearChips.append(...chips);
  }

  function buildScenes() {
    const yearData = getYearData();
    resetSceneNavigation();
    sceneTrack.replaceChildren();
    sceneList = [];

    const add = (section) => {
      if (!section) return;
      sceneTrack.append(section);
      sceneList.push(section);
    };

    add(buildCover());

    if (yearData) {
      if (Number(yearData.posts) > 0) {
        add(buildTotal(yearData));
        add(buildMonths(yearData));
      }
      add(buildWeekday(yearData));
      add(buildCalendar(yearData));
      add(buildTopTweets(yearData));
      add(buildTags(yearData));
      add(buildMutuals(yearData));
      add(buildWords(yearData));
    }

    add(buildLikes());
    add(buildPrivacy());
    add(buildFinal());
    updateShareRanking(yearData);

    storyProgressFill.replaceChildren(...sceneList.map(() => el('span')));
    sceneTrack.scrollTop = 0;
    setCurrent(0);
  }

  /* ------------------------------------------------------------------ */
  /* Scenes                                                             */
  /* ------------------------------------------------------------------ */

  function sceneShell(name, modifier) {
    const section = el('section', modifier ? `scene scene--${modifier}` : 'scene');
    section.dataset.scene = name;
    section.setAttribute('aria-label', SCENE_LABELS[name] || name);
    const inner = el('div', 'scene-inner');
    section.append(inner);
    return { section, inner };
  }

  function buildCover() {
    const { section, inner } = sceneShell('cover', 'cover');
    const year = activeYear ?? new Date().getFullYear();
    const account = stats ? stats.account : null;

    const logo = el('img', 'x-logo cover-bird');
    logo.src = X_LOGO;
    logo.alt = '';
    logo.width = 56;
    logo.height = 56;
    inner.append(logo);

    inner.append(el('p', 'eyebrow reveal', 'TWITTER ARŞİVİ'));
    inner.append(el('p', 'cover-wrapped eyebrow reveal', 'WRAPPED'));
    inner.append(el('div', 'cover-year reveal', String(year)));

    if (account && account.handle) {
      inner.append(el('p', 'cover-handle reveal', `@${account.handle}`));
    }

    let line = `${year} özetin`;
    if (!getYearData()) {
      line = 'Sessiz bir yıl';
    } else {
      const created = parseCreatedAt(account && account.createdAt);
      if (created && created.getFullYear() <= year) {
        line = `Twitter'da ${year - created.getFullYear() + 1}. yılın`;
      }
    }

    inner.append(el('p', 'cover-line reveal', line));
    inner.append(el('p', 'cover-hint reveal', 'Kaydır'));

    return section;
  }

  function buildTotal(yearData) {
    const { section, inner } = sceneShell('total');
    const posts = Number(yearData.posts) || 0;
    const replies = Number(yearData.replies) || 0;
    const retweets = Number(yearData.retweets) || 0;

    inner.append(el('p', 'eyebrow reveal', 'TOPLAM'));

    const number = el('div', 'stat-number reveal', NUMBER.format(posts));
    number.dataset.len = String(posts).length;
    inner.append(number);

    inner.append(el('p', 'stat-line reveal', 'gönderi paylaştın'));

    const days = daysElapsed(Number(yearData.year));
    const average = days > 0 ? posts / days : 0;
    const activeDays = Array.isArray(yearData.activeDays) ? yearData.activeDays.length : 0;
    const pieces = [`${yearData.year} yılında`];
    if (posts > 0 && average >= 0.1) {
      pieces.push(`günde ortalama ${AVERAGE.format(average)}`);
    } else if (activeDays > 0) {
      pieces.push(`${NUMBER.format(activeDays)} gün aktif`);
    }
    inner.append(el('p', 'footnote reveal', pieces.join(' · ')));

    if (replies > 0 || retweets > 0) {
      inner.append(el('p', 'footnote reveal',
        `${NUMBER.format(replies)} yanıt · ${NUMBER.format(retweets)} retweet`));
    }

    return section;
  }

  function buildMonths(yearData) {
    const months = numbers(yearData.months, 12);
    const max = Math.max(...months);
    if (max <= 0) return null;

    const { section, inner } = sceneShell('months');
    const year = Number(yearData.year);
    const maxIndexes = months
      .map((value, index) => (value === max ? index : -1))
      .filter((index) => index >= 0);
    const monthNames = maxIndexes.map((index) => monthLong(year, index));
    const title = monthNames.length > 1
      ? `En yoğun ayların ${LIST.format(monthNames)}.`
      : `En yoğun ayın ${monthNames[0]}.`;

    inner.append(el('h2', 'scene-title reveal', title));

    const chart = el('div', 'chart-months reveal');
    chart.setAttribute('role', 'img');
    chart.setAttribute('aria-label', months.map((value, index) => `${MONTHS[index]} ${NUMBER.format(value)}`).join(', '));

    months.forEach((value, index) => {
      const column = el('div', value === max ? 'month-col is-max' : 'month-col');
      const bar = el('span', 'month-bar');
      bar.style.setProperty('--v', (value / max).toFixed(3));
      bar.style.setProperty('--bar-delay', `${index * 18}ms`);
      column.append(bar, el('span', 'month-name', MONTHS[index]));
      chart.append(column);
    });

    inner.append(chart);
    const footnote = monthNames.length > 1
      ? `${LIST.format(monthNames)} · her biri ${NUMBER.format(max)} gönderi`
      : `${monthNames[0]} · ${NUMBER.format(max)} gönderi`;
    inner.append(el('p', 'footnote reveal', footnote));

    return section;
  }

  function buildWeekday(yearData) {
    const weekdays = numbers(yearData.weekdays, 7);
    const hours = numbers(yearData.hours, 24);
    const max = Math.max(...weekdays);
    if (max <= 0) return null;

    const maxDays = weekdays
      .map((value, index) => (value === max ? index : -1))
      .filter((index) => index >= 0);
    const dayNames = maxDays.map((index) => WEEKDAYS_LONG[index].toLocaleLowerCase('tr-TR'));
    const peak = Math.max(...hours);
    const peakHour = hours.indexOf(peak);

    const { section, inner } = sceneShell('weekday', 'night');
    inner.append(el('p', 'eyebrow reveal', 'GÜN VE SAAT'));
    const title = dayNames.length > 1
      ? `En çok ${LIST.format(dayNames)} günleri yazdın.`
      : `En çok ${dayNames[0]} günleri yazdın.`;
    inner.append(el('h2', 'scene-title reveal', title));

    const bars = el('div', 'bars reveal');
    weekdays.forEach((value, index) => {
      const row = el('div', value === max ? 'bar-row is-max' : 'bar-row');
      row.append(el('span', 'bar-label', WEEKDAYS[index]));

      const track = el('span', 'bar-track');
      const fill = el('span', 'bar-fill');
      fill.style.setProperty('--v', (value / max).toFixed(3));
      fill.style.setProperty('--bar-delay', `${index * 28}ms`);
      track.append(fill);

      row.append(track, el('span', 'bar-value', NUMBER.format(value)));
      bars.append(row);
    });
    inner.append(bars);

    if (peak > 0) {
      inner.append(el('p', 'stat-line reveal', `En çok ${hourRange(peakHour)} arasında yazdın.`));
    }

    return section;
  }

  function buildCalendar(yearData) {
    const activeDays = Array.isArray(yearData.activeDays) ? yearData.activeDays : [];
    if (!activeDays.length) return null;

    const active = new Set(activeDays);
    const year = Number(yearData.year);
    const streak = Number(yearData.streak) || 0;

    const { section, inner } = sceneShell('calendar');
    inner.append(el('p', 'eyebrow reveal', 'TAKVİM'));
    inner.append(el('h2', 'scene-title reveal',
      streak > 1
        ? `Üst üste ${NUMBER.format(streak)} gün yazdın.`
        : `${NUMBER.format(activeDays.length)} gün aktif.`));

    const calendar = el('div', 'year-calendar reveal');
    calendar.setAttribute('aria-hidden', 'true');

    for (let month = 0; month < 12; month += 1) {
      const group = el('div', 'cal-month');
      group.append(el('span', 'cal-month-name', MONTHS[month]));

      const days = el('div', 'cal-days');
      for (let day = 1; day <= 31; day += 1) {
        const cell = el('span', 'cal-day');
        if (active.has(`${year}-${pad2(month + 1)}-${pad2(day)}`)) cell.classList.add('is-on');
        days.append(cell);
      }

      group.append(days);
      calendar.append(group);
    }

    inner.append(calendar);
    inner.append(el('p', 'footnote reveal', `${NUMBER.format(activeDays.length)} gün aktif · en uzun seri ${NUMBER.format(streak)} gün`));
    const peak = yearData.peakDay;
    if (peak && peak.count > 1) {
      const label = peak.tied ? 'En yoğun günlerinden biri' : 'En yoğun gün';
      inner.append(el('p', 'footnote reveal',
        `${label}: ${formatDate(peak.date)} · ${NUMBER.format(peak.count)} gönderi`));
    }

    return section;
  }

  function selectedRankings(yearData) {
    return (rankAllTime ? stats?.rankedTweets : yearData?.rankedTweets) ?? {};
  }

  function storyMetric(rankings) {
    if (rankings[rankMetric]?.length) return rankMetric;
    return Object.keys(RANK_METRICS).find((metric) => rankings[metric]?.length);
  }

  function updateShareRanking(yearData) {
    const rankings = selectedRankings(yearData);
    const storyRank = storyMetric(rankings);
    const note = byId('story-rank-note');
    if (note) {
      note.hidden = !storyRank;
      note.textContent = storyRank
        ? `${RANK_METRICS[storyRank].button} · ${rankAllTime ? 'Tüm zamanlar' : yearData.year}`
        : '';
    }
    const quoteToggle = byId('share-quote')?.closest('label');
    if (quoteToggle) {
      quoteToggle.hidden = !Object.keys(RANK_METRICS).some((metric) => rankings[metric]?.[0]?.text);
    }
  }

  function tweetMeta(tweet) {
    return `${formatDate(tweet.date)} · ${NUMBER.format(tweet.likes)} beğeni · ${NUMBER.format(tweet.retweets)} RT`;
  }

  function buildTopTweets(yearData) {
    if (!stats.rankedTweets?.likes?.length && !stats.rankedTweets?.retweets?.length) return null;
    const { section, inner } = sceneShell('topLiked');
    inner.append(el('h2', 'scene-title reveal', 'Yılın Tweetleri'));

    const controls = el('div', 'rank-controls reveal');
    const metricGroup = el('div', 'rank-group');
    metricGroup.setAttribute('role', 'group');
    metricGroup.setAttribute('aria-label', 'Sıralama ölçütü');
    const periodGroup = el('div', 'rank-group');
    periodGroup.setAttribute('role', 'group');
    periodGroup.setAttribute('aria-label', 'Sıralama dönemi');
    const metricButtons = Object.entries(RANK_METRICS).map(([metric, { button }]) => {
      const control = el('button', 'year-chip', button);
      control.type = 'button';
      control.addEventListener('click', () => {
        rankMetric = metric;
        render();
      });
      metricGroup.append(control);
      return [control, metric];
    });
    const periodButtons = [[false, 'Seçili yıl'], [true, 'Tüm zamanlar']].map(([allTime, label]) => {
      const control = el('button', 'year-chip', label);
      control.type = 'button';
      if (!allTime) control.setAttribute('aria-label', `Seçili yıl: ${yearData.year}`);
      control.addEventListener('click', () => {
        rankAllTime = allTime;
        render();
      });
      periodGroup.append(control);
      return [control, allTime];
    });
    controls.append(metricGroup, periodGroup);

    const featured = el('div', 'rank-featured reveal');
    featured.setAttribute('aria-live', 'polite');
    const badge = el('p', 'eyebrow');
    const quote = el('blockquote', 'quote rank-quote');
    const meta = el('p', 'quote-meta');
    featured.append(badge, quote, meta);

    const open = el('button', 'btn reveal', 'İlk 10’u aç');
    open.type = 'button';
    open.setAttribute('aria-haspopup', 'dialog');
    const dialog = el('dialog', 'rank-dialog');
    dialog.setAttribute('aria-labelledby', 'rank-dialog-title');
    const head = el('div', 'rank-dialog-head');
    const title = el('h3');
    title.id = 'rank-dialog-title';
    const close = el('button', 'link-btn', 'Kapat');
    close.type = 'button';
    close.addEventListener('click', () => dialog.close());
    head.append(title, close);
    const list = el('ol', 'rank-list');
    list.setAttribute('role', 'list');
    dialog.append(head, list);
    dialog.addEventListener('close', () => list.replaceChildren());
    open.addEventListener('click', () => {
      const tweets = selectedRankings(yearData)[rankMetric] ?? [];
      const period = rankAllTime ? 'Tüm zamanlar' : yearData.year;
      title.textContent = `${RANK_METRICS[rankMetric].title} · ${period}`;
      list.replaceChildren(...tweets.map((tweet, index) => {
        const li = el('li');
        const details = el('details');
        const summary = el('summary');
        summary.append(
          el('b', null, `${pad2(index + 1)} · ${shorten(tweet.text, 72) || 'Metinsiz gönderi'}`),
          el('span', 'quote-meta', tweetMeta(tweet))
        );
        details.append(summary, el('p', 'rank-full-text', tweet.text || 'Metinsiz gönderi'));
        li.append(details);
        return li;
      }));
      dialog.showModal();
    });

    function render() {
      metricButtons.forEach(([button, metric]) => button.setAttribute('aria-pressed', String(metric === rankMetric)));
      periodButtons.forEach(([button, allTime]) => button.setAttribute('aria-pressed', String(allTime === rankAllTime)));
      const tweet = selectedRankings(yearData)[rankMetric]?.[0];
      badge.textContent = RANK_METRICS[rankMetric].title;
      quote.textContent = tweet ? shorten(tweet.text, 180) || 'Metinsiz gönderi' : 'Bu dönemde sıralanacak gönderi yok.';
      meta.textContent = tweet ? tweetMeta(tweet) : '';
      open.hidden = !tweet;
      updateShareRanking(yearData);
    }

    inner.append(controls, featured, open, el('p', 'footnote reveal', 'Sayılar arşivin hazırlandığı ana ait.'), dialog);
    render();
    return section;
  }

  function buildTags(yearData) {
    const hashtags = (Array.isArray(yearData.hashtags) ? yearData.hashtags : [])
      .filter((item) => item && Number(item.count) > 0)
      .slice(0, 3);
    const mentions = (Array.isArray(yearData.mentions) ? yearData.mentions : [])
      .filter((item) => item && Number(item.count) > 0)
      .slice(0, 3);

    if (!hashtags.length && !mentions.length) return null;

    const { section, inner } = sceneShell('tags');
    const title = hashtags.length && mentions.length
      ? 'En çok kullandığın etiketler ve hesaplar.'
      : hashtags.length
        ? 'En çok kullandığın etiketler.'
        : 'En çok etiketlediğin hesaplar.';
    inner.append(el('h2', 'scene-title reveal', title));

    const list = (items, makeName) => {
      const ul = el('ul', 'list reveal');
      items.forEach((item, index) => {
        const row = el('li', 'list-row');
        row.append(
          el('span', 'list-rank', pad2(index + 1)),
          el('span', 'list-name', makeName(item)),
          el('span', 'list-value', `${NUMBER.format(Number(item.count) || 0)} kez`)
        );
        ul.append(row);
      });
      return ul;
    };

    if (hashtags.length) {
      inner.append(el('p', 'eyebrow reveal', 'ETİKETLER'));
      inner.append(list(hashtags, (item) => {
        const tag = String(item.tag || '');
        return tag.startsWith('#') ? tag : `#${tag}`;
      }));
    }

    if (mentions.length) {
      inner.append(el('p', 'eyebrow reveal', 'ETİKETLEDİĞİN HESAPLAR'));
      inner.append(list(mentions, (item) => {
        const handle = String(item.handle || '');
        return handle.startsWith('@') ? handle : `@${handle}`;
      }));
    }

    return section;
  }

  function buildWords(yearData) {
    const words = (Array.isArray(yearData.words) ? yearData.words : [])
      .filter((item) => item && item.word && Number(item.count) > 0)
      .slice(0, 5);

    if (!words.length) return null;

    const { section, inner } = sceneShell('words');
    inner.append(el('p', 'eyebrow reveal', 'KELİMELER'));
    inner.append(el('h2', 'scene-title reveal',
      words.length > 1 ? 'En çok kullandığın kelimeler.' : 'En çok kullandığın kelime.'));

    const ul = el('ul', 'list reveal');
    words.forEach((item, index) => {
      const row = el('li', 'list-row');
      row.append(
        el('span', 'list-rank', pad2(index + 1)),
        el('span', 'list-name', String(item.word)),
        el('span', 'list-value', `${NUMBER.format(Number(item.count) || 0)} kez`)
      );
      ul.append(row);
    });
    inner.append(ul);

    return section;
  }

  function buildMutuals(yearData) {
    const mutuals = Array.isArray(yearData.mutuals) ? yearData.mutuals : [];
    if (!mutuals.length) return null;

    const { section, inner } = sceneShell('mutuals');
    inner.append(el('p', 'eyebrow reveal', 'KARŞILIKLI TAKİP'));
    inner.append(el('h2', 'scene-title reveal', 'En çok mention attığın mutualler'));

    const ul = el('ul', 'list reveal');
    mutuals.forEach((item, index) => {
      const row = el('li', 'list-row');
      const account = el('div', 'mutual-account');
      account.append(el('span', 'list-name', `@${item.handle}`));
      const firstSeen = formatDate(item.firstSeen);
      if (firstSeen) {
        const years = item.years > 1 ? ` · ${NUMBER.format(item.years)} farklı yıl` : '';
        account.append(el('small', 'mutual-history', `İlk: ${firstSeen}${years}`));
      }
      row.append(
        el('span', 'list-rank', pad2(index + 1)),
        account,
        el('span', 'list-value', `${NUMBER.format(item.count)} gönderi`)
      );
      ul.append(row);
    });
    inner.append(ul);
    inner.append(el('p', 'footnote reveal',
      'Gönderi sayısı seçili yıla ait. İlk tarih, arşivdeki ilk mention veya yanıtın; takipleşmenin başlangıcı arşivde yok.'));

    return section;
  }

  function buildPrivacy() {
    const { section, inner } = sceneShell('privacy', 'night');
    inner.append(el('p', 'eyebrow reveal', 'GİZLİLİK'));
    inner.append(el('h2', 'scene-title reveal',
      'Twitter senin hakkında, senin unuttuğundan çok daha fazlasını biliyor.'));
    inner.append(el('p', 'privacy-copy reveal',
      'Özel mesajların, giriş yaptığın IP adresleri, gördüğün reklamlar ve senin hakkında çıkarılmış ilgi alanları arşivde duruyor olabilir.'));
    inner.append(el('p', 'privacy-copy reveal',
      'Paylaşmadan önce adres, telefon veya konum gibi ayrıntıları bir kez daha düşün. Dikkatli ol.'));

    return section;
  }

  function buildLikes() {
    if (!stats || stats.likes.total <= 0) return null;

    const { section, inner } = sceneShell('likes');
    inner.append(el('p', 'eyebrow reveal', 'BEĞENİLER'));

    const number = el('div', 'stat-number reveal', NUMBER.format(stats.likes.total));
    number.dataset.len = String(stats.likes.total).length;
    inner.append(number);
    inner.append(el('p', 'stat-line reveal', 'gönderi beğendin'));
    inner.append(el('p', 'footnote reveal', 'Beğeni tarihi arşivde yok; bu sayı tüm zamanlar.'));

    const top = stats.likes.topAccounts
      .filter((item) => item && Number(item.count) > 0)
      .slice(0, 3);

    if (top.length) {
      inner.append(el('p', 'eyebrow reveal', 'EN ÇOK BEĞENDİKLERİN'));

      const ul = el('ul', 'list reveal');
      top.forEach((item, index) => {
        const row = el('li', 'list-row');
        const handle = String(item.handle || '');
        row.append(
          el('span', 'list-rank', pad2(index + 1)),
          el('span', 'list-name', handle.startsWith('@') ? handle : `@${handle}`),
          el('span', 'list-value', NUMBER.format(Number(item.count) || 0))
        );
        ul.append(row);
      });
      inner.append(ul);
    } else {
      inner.append(el('p', 'footnote reveal', 'Hangi hesapları beğendiğin arşivde yazmıyor.'));
    }

    return section;
  }

  function buildFinal() {
    const yearData = getYearData();
    const year = activeYear ?? new Date().getFullYear();
    const account = stats ? stats.account : null;
    const { section, inner } = sceneShell('final', 'final');

    inner.append(el('h2', 'scene-title reveal', "WRAPPED'IN HAZIR"));

    const receipt = el('div', 'receipt reveal');
    const head = el('div', 'receipt-head');
    const mark = el('span', 'receipt-mark');
    const bird = el('img', 'x-logo receipt-bird');
    bird.src = X_LOGO;
    bird.alt = '';
    bird.width = 18;
    bird.height = 18;
    mark.append(bird, document.createTextNode('TWITTER WRAPPED'));
    head.append(mark, el('span', null, String(year)));
    receipt.append(head);

    const row = (label, value, kind) => {
      const line = el('div', kind ? `receipt-row receipt-row--${kind}` : 'receipt-row');
      line.append(el('span', null, label), el('b', null, value));
      receipt.append(line);
    };

    row('Gönderi', NUMBER.format(yearData ? Number(yearData.posts) || 0 : 0), 'stat');
    row('Beğeni (tüm zamanlar)', NUMBER.format(stats ? stats.likes.total : 0), 'stat');

    const insights = [];
    const mention = (Array.isArray(yearData && yearData.mentions) ? yearData.mentions : [])
      .find((item) => item && Number(item.count) > 0);
    const mentionHandle = mention ? String(mention.handle || '').trim() : '';
    if (mentionHandle) {
      insights.push(['En çok etiketlediğin', mentionHandle.startsWith('@') ? mentionHandle : `@${mentionHandle}`]);
    }

    const months = numbers(yearData ? yearData.months : null, 12);
    const monthPeak = Math.max(...months);
    if (monthPeak > 0) {
      const peakMonths = months
        .map((value, index) => (value === monthPeak ? MONTHS[index] : null))
        .filter(Boolean);
      insights.push([peakMonths.length > 1 ? 'En yoğun aylar' : 'En yoğun ay', peakMonths.join(', ')]);
    }

    const streak = Number(yearData ? yearData.streak : 0) || 0;
    const activeDays = Array.isArray(yearData && yearData.activeDays) ? yearData.activeDays : [];
    if (streak > 1) {
      insights.push(['En uzun seri', `${NUMBER.format(streak)} gün`]);
    } else if (activeDays.length) {
      insights.push(['Aktif gün', NUMBER.format(activeDays.length)]);
    }

    if (insights.length) {
      receipt.append(el('div', 'receipt-sep'));
      insights.forEach(([label, value]) => row(label, value, 'insight'));
    }

    inner.append(receipt);

    function shareOption(id, label, checked, onChange) {
      const toggle = el('label', 'toggle reveal');
      const checkbox = el('input');
      checkbox.type = 'checkbox';
      checkbox.id = id;
      checkbox.checked = checked;
      checkbox.addEventListener('change', () => onChange(checkbox.checked));
      toggle.append(checkbox, el('span', null, label));
      inner.append(toggle);
    }

    if (account?.handle || yearData?.mentions?.length) {
      shareOption('share-handle', 'Kullanıcı adlarını paylaşıma ekle', showHandle, (checked) => { showHandle = checked; });
    }
    if (stats?.rankedTweets?.likes?.length || stats?.rankedTweets?.retweets?.length) {
      shareOption('share-quote', 'Tweet metnini karta ekle', shareQuote, (checked) => { shareQuote = checked; });
    }

    const status = el('p', 'share-status footnote');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.hidden = true;

    const actions = el('div', 'share-actions reveal');
    const wide = el('button', 'btn', 'X · 16:9');
    wide.type = 'button';
    wide.id = 'download-card-wide';
    wide.setAttribute('aria-label', 'X kartını indir (16:9)');
    const portrait = el('button', 'btn btn--ghost', 'Story · 9:16');
    portrait.type = 'button';
    portrait.id = 'download-card';
    portrait.setAttribute('aria-label', 'Story kartını indir (9:16)');
    const note = el('small', 'share-rank-note');
    note.id = 'story-rank-note';
    portrait.append(note);
    portrait.setAttribute('aria-describedby', note.id);
    const copy = el('button', 'link-btn', 'Metni kopyala');
    copy.type = 'button';
    copy.id = 'copy-text';

    actions.append(wide, portrait, copy);
    inner.append(actions, status);

    wide.addEventListener('click', () => downloadCard(wide, status, 'wide'));
    portrait.addEventListener('click', () => downloadCard(portrait, status, 'story'));
    copy.addEventListener('click', () => copyShareText(copy, status));

    const restart = el('button', 'link-btn reveal', 'Baştan başla');
    restart.type = 'button';
    restart.id = 'restart';
    restart.addEventListener('click', backToLanding);
    inner.append(restart);

    const notes = [];
    if (stats && stats.totals.posts > 0) {
      notes.push(`Tüm zamanlar: ${NUMBER.format(stats.totals.posts)} gönderi · ${NUMBER.format(stats.totals.years)} yıl`);
    }
    if (stats && stats.archive.files > 0) {
      notes.push(`Arşiv: ${NUMBER.format(stats.archive.files)} dosya`);
    }
    if (notes.length) inner.append(el('p', 'footnote reveal final-meta', notes.join(' · ')));

    return section;
  }

  /* ------------------------------------------------------------------ */
  /* Navigation                                                         */
  /* ------------------------------------------------------------------ */

  function setCurrent(index) {
    if (!sceneList[index] || current === index) return;

    story.dataset.direction = index < current ? 'back' : 'forward';
    sceneList[current]?.classList.remove('is-active');
    current = index;
    sceneList[index].classList.add('is-active');

    Array.from(storyProgressFill.children).forEach((step, position) => {
      step.classList.toggle('is-seen', position < index);
      step.classList.toggle('is-current', position === index);
    });

    sceneCount.textContent = `${index + 1} / ${sceneList.length}`;
    prevScene.disabled = index === 0;
    nextScene.disabled = index === sceneList.length - 1;

    const label = sceneList[index].getAttribute('aria-label') || '';
    sceneLive.textContent = `Sahne ${index + 1} / ${sceneList.length}${label ? `: ${label}` : ''}`;
  }

  function syncSceneToScroll() {
    if (sceneFrame || story.hidden) return;

    sceneFrame = requestAnimationFrame(() => {
      sceneFrame = 0;
      const middle = sceneTrack.scrollTop + sceneTrack.clientHeight / 2;
      const index = sceneList.findIndex((scene) => scene.offsetTop + scene.offsetHeight > middle);
      if (requestedScene === index) requestedScene = null;
      setCurrent(index);
    });
  }

  function goBy(step) {
    if (story.hidden || current < 0) return;
    const origin = requestedScene ?? current;
    const next = Math.max(0, Math.min(sceneList.length - 1, origin + step));
    if (next === origin) return;

    requestedScene = next;
    sceneList[next].scrollIntoView({ behavior: REDUCED_MOTION.matches ? 'instant' : 'smooth', block: 'start' });
  }

  function resetSceneNavigation() {
    if (sceneFrame) cancelAnimationFrame(sceneFrame);
    sceneFrame = 0;
    current = -1;
    requestedScene = null;
  }

  function clearResults() {
    stopWorker();
    stats = null;
    activeYear = null;
    showHandle = false;
    shareQuote = false;
    rankMetric = 'likes';
    rankAllTime = false;
    sceneList = [];
    resetSceneNavigation();

    for (const url of shareUrls) URL.revokeObjectURL(url);
    shareUrls.clear();

    sceneTrack.replaceChildren();
    yearChips.replaceChildren();
    storyProgressFill.replaceChildren();
    sceneLive.textContent = '';
    fileInput.value = '';
    resetProgress();
  }

  function backToLanding() {
    clearResults();
    showScreen(landing);
    window.scrollTo(0, 0);
    drop.focus({ preventScroll: true });
  }

  /* ------------------------------------------------------------------ */
  /* Share card                                                         */
  /* ------------------------------------------------------------------ */

  function includeHandle() {
    return Boolean(stats && stats.account && stats.account.handle && showHandle);
  }

  function shareText() {
    const year = activeYear ?? new Date().getFullYear();
    const yearData = getYearData();
    const facts = [];

    if (yearData && Number(yearData.posts) > 0) {
      facts.push(`${NUMBER.format(Number(yearData.posts))} gönderi`);
    } else {
      facts.push('sessiz bir yıl');
    }

    const best = yearData?.rankedTweets?.likes?.[0];
    const mostShared = yearData?.rankedTweets?.retweets?.[0];
    if (best) {
      facts.push(`en çok beğenilen gönderimde ${NUMBER.format(best.likes)} beğeni`);
    }
    if (mostShared) {
      facts.push(`en çok paylaşılan gönderimde ${NUMBER.format(mostShared.retweets)} RT`);
    }

    if (showHandle && yearData && Array.isArray(yearData.mentions) && yearData.mentions.length) {
      const topMention = yearData.mentions.find((item) => item && Number(item.count) > 0);
      if (topMention) {
        const handle = String(topMention.handle || '').replace(/^@/, '');
        if (handle) {
          facts.push(`en çok @${handle} hesabını etiketledim`);
        }
      }
    }

    if (yearData && Array.isArray(yearData.words) && yearData.words.length) {
      const topWord = yearData.words.find((item) => item && item.word && Number(item.count) > 0);
      if (topWord) {
        facts.push(`en çok “${String(topWord.word)}” kelimesini kullandım`);
      }
    }

    if (stats && stats.likes.total > 0) {
      facts.push(`tüm zamanlarda ${NUMBER.format(stats.likes.total)} beğeni`);
    }

    const handle = includeHandle() ? ` · @${stats.account.handle}` : '';
    return `${year} Twitter Wrapped'im: ${facts.join(', ')}. wrapped.fezadan.org${handle}`;
  }

  async function ensureFonts() {
    if (!document.fonts) return;

    try {
      await Promise.all([
        document.fonts.load('700 100px "Space Grotesk"'),
        document.fonts.load('500 100px "Space Grotesk"'),
      ]);
    } catch (error) {
      /* A missing face must not block the download. */
    }

    try {
      await document.fonts.ready;
    } catch (error) {
      /* Ignore; draw with whatever is available. */
    }
  }

  function loadImage(src) {
    return new Promise((resolve) => {
      const image = new Image();
      image.onload = () => resolve(image);
      image.onerror = () => resolve(null);
      image.src = src;
    });
  }

  function loadXLogo() {
    return loadImage(X_LOGO);
  }

  function drawTracked(ctx, text, x, y, spacing) {
    let cursor = x;
    for (const character of text) {
      ctx.fillText(character, cursor, y);
      cursor += ctx.measureText(character).width + spacing;
    }
    return Math.max(0, cursor - x - spacing);
  }

  function paintCardBackdrop(ctx, width, height) {
    const base = ctx.createLinearGradient(-120, -80, width + 80, height + 40);
    base.addColorStop(0, '#FF4B3E');
    base.addColorStop(0.16, '#FF6A2C');
    base.addColorStop(0.32, '#FF8A00');
    base.addColorStop(0.48, '#C6FF00');
    base.addColorStop(0.64, '#7CFF6B');
    base.addColorStop(0.79, '#00E5FF');
    base.addColorStop(0.92, '#6FD0FF');
    base.addColorStop(1, '#B69CFF');
    ctx.fillStyle = base;
    ctx.fillRect(0, 0, width, height);

    const fields = [
      { x: 180, y: 240, radius: 620, color: '255, 92, 168', alpha: 0.9 },
      { x: 960, y: 520, radius: 700, color: '0, 229, 255', alpha: 0.7 },
      { x: 140, y: 1180, radius: 700, color: '124, 255, 107', alpha: 0.85 },
      { x: 1010, y: 1240, radius: 620, color: '182, 156, 255', alpha: 0.75 },
    ];

    ctx.save();
    ctx.globalCompositeOperation = 'soft-light';
    fields.forEach((field) => {
      const glow = ctx.createRadialGradient(field.x, field.y, 0, field.x, field.y, field.radius);
      glow.addColorStop(0, `rgba(${field.color}, ${field.alpha})`);
      glow.addColorStop(0.5, `rgba(${field.color}, ${field.alpha * 0.45})`);
      glow.addColorStop(1, `rgba(${field.color}, 0)`);
      ctx.fillStyle = glow;
      ctx.fillRect(0, 0, width, height);
    });
    ctx.restore();

    drawCardGrain(ctx, width, height);
  }

  function drawCardGrain(ctx, width, height) {
    const tile = document.createElement('canvas');
    tile.width = 160;
    tile.height = 160;
    const tileCtx = tile.getContext('2d');
    if (!tileCtx) return;

    const image = tileCtx.createImageData(tile.width, tile.height);
    let seed = 20260101;
    for (let index = 0; index < image.data.length; index += 4) {
      seed = (seed * 1664525 + 1013904223) % 4294967296;
      const value = Math.floor((seed / 4294967296) * 255);
      image.data[index] = value;
      image.data[index + 1] = value;
      image.data[index + 2] = value;
      image.data[index + 3] = 34;
    }
    tileCtx.putImageData(image, 0, 0);

    const pattern = ctx.createPattern(tile, 'repeat');
    if (!pattern) return;

    ctx.save();
    ctx.globalAlpha = 0.5;
    ctx.fillStyle = pattern;
    ctx.fillRect(0, 0, width, height);
    ctx.restore();
  }

  function canvasBlob(canvas) {
    return new Promise((resolve, reject) => {
      canvas.toBlob((blob) => {
        if (blob) resolve(blob);
        else reject(new Error('PNG oluşturulamadı'));
      }, 'image/png');
    });
  }

  async function renderShareCard(format, { year, yearData, handle, likes, winners }) {
    const { width, height } = CARD[format];
    const wide = format === 'wide';
    const logoPromise = loadXLogo();
    const brandPromise = loadImage(CARD_BRAND);
    await ensureFonts();
    const logo = await logoPromise;
    const brand = await brandPromise;

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (!ctx) throw new Error('Canvas yok');

    const margin = wide ? 68 : 84;
    const panelX = wide ? 650 : 0;
    const panelY = wide ? 0 : 900;
    paintCardBackdrop(ctx, wide ? panelX : width, height);

    const setFont = (size, weight) => {
      ctx.font = `${weight} ${size}px "Space Grotesk"`;
    };

    const inkWidth = (metrics) => (
      Number.isFinite(metrics.actualBoundingBoxLeft)
        ? metrics.actualBoundingBoxLeft + metrics.actualBoundingBoxRight
        : metrics.width
    );

    const fitType = (text, maxWidth, maxSize) => {
      let size = maxSize;
      for (; size > 48; size -= 2) {
        setFont(size, 700);
        if (inkWidth(ctx.measureText(text)) <= maxWidth) break;
      }
      setFont(size, 700);
      return ctx.measureText(text);
    };

    const drawType = (text, x, y, maxWidth, maxSize) => {
      const metrics = fitType(text, maxWidth, maxSize);
      const left = Number.isFinite(metrics.actualBoundingBoxLeft) ? metrics.actualBoundingBoxLeft : 0;
      ctx.fillText(text, x - left, y, maxWidth);
    };

    const rule = (y, alpha) => {
      ctx.strokeStyle = `rgba(244, 241, 234, ${alpha})`;
      ctx.lineWidth = 2;
      ctx.beginPath();
      ctx.moveTo(panelX + margin, y);
      ctx.lineTo(width - margin, y);
      ctx.stroke();
    };

    ctx.textBaseline = 'alphabetic';
    ctx.textAlign = 'left';

    if (logo) {
      try {
        if (typeof logo.decode === 'function') await logo.decode();
      } catch (error) {
        /* Draw the loaded SVG anyway. */
      }
      ctx.drawImage(logo, margin, margin, 56, 56);
    }

    ctx.fillStyle = CARD.ink;
    ctx.globalAlpha = 0.8;
    setFont(23, 700);
    drawTracked(ctx, 'TWITTER ARŞİVİ', margin + 82, margin + 38, 4);
    ctx.globalAlpha = 1;

    const mastheadWidth = (wide ? panelX : width) - margin * 2;
    drawType(String(year), margin, wide ? 414 : 530, mastheadWidth, 480);
    drawType('WRAPPED', margin, wide ? 538 : 742, mastheadWidth, 260);
    if (handle) {
      setFont(wide ? 32 : 36, 700);
      ctx.fillText(`@${handle}`, margin, wide ? 617 : 816, mastheadWidth);
    }
    if (wide) {
      setFont(26, 500);
      ctx.fillText('wrapped.fezadan.org', margin, height - margin);
    }

    ctx.fillRect(panelX, panelY, width - panelX, height - panelY);
    ctx.fillStyle = CARD.paper;
    ctx.globalAlpha = 0.42;
    setFont(22, 700);
    drawTracked(ctx, 'YILIN SAYILARI', panelX + margin, panelY + 78, 4);
    ctx.globalAlpha = 1;
    rule(panelY + 112, 0.18);

    const word = yearData?.words?.[0]?.word;
    const peak = yearData?.peakDay;
    const mutual = yearData?.mutuals?.[0];
    const rows = [
      ...winners,
      ['GÖNDERİ', NUMBER.format(yearData?.posts ?? 0)],
      ['AKTİF GÜN', NUMBER.format(yearData?.activeDays?.length ?? 0)],
      ['EN UZUN SERİ', yearData?.streak > 0 ? `${NUMBER.format(yearData.streak)} gün` : ''],
      ['EN ÇOK KULLANDIĞIN KELİME', word ? shorten(word, 24) : ''],
      ['BEĞENİ · TÜM ZAMANLAR', NUMBER.format(likes)],
    ];

    if (wide && yearData?.posts > 0) {
      if (peak?.count > 1) {
        rows.push([peak.tied ? 'EN YOĞUN GÜNLERDEN BİRİ' : 'EN YOĞUN GÜN',
          `${formatDate(peak.date, CARD_DATE)} · ${NUMBER.format(peak.count)} gönderi`]);
      } else {
        const hours = numbers(yearData.hours, 24);
        rows.push(['EN YOĞUN SAAT', hourRange(hours.indexOf(Math.max(...hours)))]);
      }
      rows.push(mutual
        ? ['EN SIK YAZDIĞIN MUTUAL’A', `${NUMBER.format(mutual.count)} gönderi`]
        : ['YANIT', NUMBER.format(yearData.replies)]);
    }
    const entries = rows.filter(([, value]) => value).slice(0, wide ? 8 : 6);

    if (wide) {
      const columnWidth = (width - panelX - margin * 2 - 36) / 2;
      entries.forEach(([label, value, quote], index) => {
        const x = panelX + margin + (index % 2) * (columnWidth + 36);
        const y = 177 + Math.floor(index / 2) * 170;
        ctx.globalAlpha = 0.7;
        setFont(22, 700);
        ctx.fillText(label, x, y, columnWidth);
        ctx.globalAlpha = 1;
        drawType(value, x, y + 64, columnWidth, 62);
        if (quote) {
          setFont(23, 500);
          ctx.fillText(quote, x, y + 93, columnWidth);
        }
        if (index % 2 === 0) rule(y + 111, 0.14);
      });
    } else {
      const step = Math.min(185, 720 / entries.length);
      entries.forEach(([label, value, quote], index) => {
        const y = panelY + 208 + index * step;
        ctx.globalAlpha = 0.7;
        setFont(26, 700);
        ctx.fillText(label, margin, y, mastheadWidth / 2);
        ctx.globalAlpha = 1;
        fitType(value, mastheadWidth / 2 - 28, 66);
        ctx.textAlign = 'right';
        ctx.fillText(value, width - margin, y + 4, mastheadWidth / 2 - 28);
        ctx.textAlign = 'left';
        if (quote) {
          setFont(25, 500);
          ctx.fillText(quote, margin, y + 35, mastheadWidth);
        }
        rule(y + (quote ? 51 : 36), 0.14);
      });
      setFont(28, 500);
      ctx.fillText('wrapped.fezadan.org', margin, height - margin);
    }

    if (brand) {
      const brandHeight = wide ? 34 : 38;
      const brandWidth = brandHeight * ((brand.naturalWidth || 160) / (brand.naturalHeight || 86));
      ctx.drawImage(brand, width - margin - brandWidth, height - margin - brandHeight + 4, brandWidth, brandHeight);
    }

    return canvasBlob(canvas);
  }

  async function downloadCard(button, status, format) {
    if (!stats) return;
    const year = activeYear ?? new Date().getFullYear();
    const yearData = getYearData();
    const rankings = selectedRankings(yearData);
    const metrics = format === 'wide' ? Object.keys(RANK_METRICS) : [storyMetric(rankings)].filter(Boolean);
    const winners = metrics.filter((metric) => rankings[metric]?.length).map((metric) => {
      const winner = rankings[metric][0];
      const { title, unit } = RANK_METRICS[metric];
      const label = `${title.toLocaleUpperCase('tr-TR')}${rankAllTime ? ' · TÜM ZAMANLAR' : ''}`;
      let text = shareQuote ? winner.text.replace(/https?:\/\/\S+/gi, '') : '';
      if (!showHandle) text = text.replace(/@[a-z0-9_]+/gi, '@…');
      const quote = shorten(text, format === 'wide' ? 38 : 72);
      return [label, `${NUMBER.format(winner[metric])} ${unit}`, quote ? `“${quote}”` : ''];
    });
    const handle = includeHandle() ? String(stats.account.handle) : '';
    const filenameHandle = handle.replace(/[^A-Za-z0-9_]/g, '');
    const filename = [`twitter-wrapped-${year}`, filenameHandle, CARD[format].ratio].filter(Boolean).join('-');
    button.disabled = true;
    status.hidden = false;
    status.textContent = 'Kart hazırlanıyor…';

    try {
      const blob = await renderShareCard(format, { year, handle, yearData, likes: stats.likes.total, winners });
      if (!button.isConnected) return;
      const url = URL.createObjectURL(blob);
      shareUrls.add(url);
      const link = el('a');
      link.href = url;
      link.download = `${filename}.png`;
      document.body.append(link);
      link.click();
      link.remove();
      window.setTimeout(() => {
        if (shareUrls.delete(url)) URL.revokeObjectURL(url);
      }, 2000);
      status.textContent = 'Kart indirildi.';
    } catch (error) {
      status.textContent = 'Kart oluşturulamadı.';
    } finally {
      button.disabled = false;
    }
  }

  async function copyToClipboard(text) {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text);
        return true;
      }
    } catch (error) {
      /* Fall through to the textarea path. */
    }

    const textarea = el('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.top = '-1000px';
    textarea.style.opacity = '0';
    document.body.append(textarea);
    textarea.select();

    let copied = false;
    try {
      copied = document.execCommand('copy');
    } catch (error) {
      copied = false;
    }

    textarea.remove();
    return copied;
  }

  async function copyShareText(button, status) {
    button.disabled = true;
    status.hidden = false;
    const copied = await copyToClipboard(shareText());
    status.textContent = copied ? 'Metin kopyalandı.' : 'Metin kopyalanamadı; elle seçebilirsin.';
    button.disabled = false;
  }

  /* ------------------------------------------------------------------ */
  /* Events                                                             */
  /* ------------------------------------------------------------------ */

  drop.tabIndex = 0;
  drop.setAttribute('role', 'button');

  drop.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' && event.key !== ' ' && event.key !== 'Spacebar') return;
    event.preventDefault();
    fileInput.click();
  });

  fileInput.addEventListener('change', () => {
    const file = fileInput.files && fileInput.files[0];
    fileInput.value = '';
    startParse(file);
  });

  drop.addEventListener('dragover', (event) => {
    event.preventDefault();
    drop.classList.add('is-dragging');
  });

  drop.addEventListener('dragleave', () => {
    drop.classList.remove('is-dragging');
  });

  drop.addEventListener('drop', (event) => {
    event.preventDefault();
    drop.classList.remove('is-dragging');
    const file = event.dataTransfer && event.dataTransfer.files ? event.dataTransfer.files[0] : null;
    startParse(file);
  });

  window.addEventListener('dragover', (event) => event.preventDefault());
  window.addEventListener('drop', (event) => event.preventDefault());

  errorRetry.addEventListener('click', () => {
    backToLanding();
  });

  cancelArchive.addEventListener('click', backToLanding);
  storyClose.addEventListener('click', backToLanding);
  window.addEventListener('pagehide', () => {
    clearResults();
    showScreen(landing);
  });

  prevScene.addEventListener('click', () => goBy(-1));
  nextScene.addEventListener('click', () => goBy(1));
  sceneTrack.addEventListener('scroll', syncSceneToScroll, { passive: true });
  sceneTrack.addEventListener('scrollend', () => {
    requestedScene = null;
    syncSceneToScroll();
  });
  sceneTrack.addEventListener('wheel', () => { requestedScene = null; }, { passive: true });
  sceneTrack.addEventListener('touchstart', () => { requestedScene = null; }, { passive: true });
  window.addEventListener('resize', syncSceneToScroll);

  document.addEventListener('keydown', (event) => {
    if (event.altKey || event.ctrlKey || event.metaKey) return;
    if (event.target instanceof Element && event.target.closest('dialog[open]')) return;

    if (event.key === 'Escape' && (!story.hidden || !loading.hidden)) {
      event.preventDefault();
      backToLanding();
      return;
    }
    if (story.hidden) return;

    const target = event.target;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT')) return;

    const isSpace = event.key === ' ' || event.key === 'Spacebar';
    if (isSpace && target && typeof target.closest === 'function' && target.closest('button, a')) return;

    let step = 0;
    if (event.key === 'ArrowDown' || event.key === 'ArrowRight' || event.key === 'PageDown' || isSpace) {
      step = 1;
    } else if (event.key === 'ArrowUp' || event.key === 'ArrowLeft' || event.key === 'PageUp') {
      step = -1;
    }

    if (!step) return;
    event.preventDefault();
    goBy(step);
  });
})();
