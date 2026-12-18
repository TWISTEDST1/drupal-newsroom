/**
 * Personal picks and the copy-link button.
 *
 * Personal picks are off until the reader turns them on. The reading history
 * is kept in this browser only and is deleted when they are turned off.
 */
(() => {
  const KEY = 'newsroom.reading';
  const MAX_HISTORY = 40;
  const DAY = 86400000;
  // Below this likeness, "Because you read" would not be a fair claim.
  const CLEAR_LINK = 0.45;

  // Returns the reading history, or null while personal picks are off.
  const read = () => {
    try { const list = JSON.parse(localStorage.getItem(KEY)); return Array.isArray(list) ? list : null; }
    catch { return null; }
  };
  const write = (list) => {
    try { localStorage.setItem(KEY, JSON.stringify(list.slice(-MAX_HISTORY))); return true; }
    catch { return false; }
  };

  // Opening a story for a few seconds counts a little; reaching its end counts fully.
  const article = document.querySelector('article[data-story]');
  if (article) {
    const id = Number(article.dataset.story);
    const remember = (weight) => {
      const history = read();
      if (!history) return;
      const before = history.find((item) => item.id === id);
      write([...history.filter((item) => item.id !== id), { id, at: Date.now(), weight: Math.max(weight, before?.weight ?? 0) }]);
    };
    setTimeout(() => remember(0.5), 4000);
    const end = [...article.querySelectorAll('.article__body :is(p, li)')].pop();
    if (end) {
      const opened = Date.now();
      const watcher = new IntersectionObserver(([entry]) => {
        if (entry.isIntersecting && Date.now() - opened > 4000) { remember(1); watcher.disconnect(); }
      });
      watcher.observe(end);
      setTimeout(() => { watcher.unobserve(end); watcher.observe(end); }, 4200);
    }

    const copy = article.querySelector('[data-copy]');
    if (copy && navigator.clipboard) {
      copy.hidden = false;
      copy.addEventListener('click', async () => {
        await navigator.clipboard.writeText(copy.dataset.copy);
        copy.parentElement.querySelector('[role=status]').textContent = copy.dataset.done;
      });
    }
  }

  // Ranks unread stories by likeness to what was read, then freshness.
  const rank = (stories, history, shown, count) => {
    const byId = new Map(stories.map((story) => [story.id, story]));
    const known = history.filter((item) => byId.has(item.id));
    if (!known.length) return [];
    const pull = (item) => item.weight * 0.5 ** ((Date.now() - item.at) / DAY / 14);
    const total = known.reduce((sum, item) => sum + pull(item), 0) || 1;
    const newest = Math.max(...stories.map((story) => story.created));
    const seen = new Set([...shown, ...history.map((item) => item.id)]);
    const pool = stories.filter((story) => !seen.has(story.id)).map((story) => {
      let interest = 0, strongest = 0, because = null;
      for (const item of known) {
        const part = pull(item) * (byId.get(item.id).alike[story.id] ?? 0);
        interest += part;
        if (part > strongest && byId.get(item.id).alike[story.id] >= CLEAR_LINK) { strongest = part; because = byId.get(item.id); }
      }
      const fresh = 0.5 ** ((newest - story.created) / 86400 / 45);
      return { story, because, fresh, score: 0.8 * (interest / total) + 0.2 * fresh };
    });

    const picks = [];
    const take = (value) => {
      const rest = pool.filter((item) => !picks.includes(item));
      if (!rest.length) return null;
      const best = rest.reduce((a, b) => (value(b) > value(a) ? b : a));
      picks.push(best);
      return best;
    };
    const repeat = (item) => Math.max(0, ...picks.map((pick) => pick.story.alike[item.story.id] ?? 0));
    while (picks.length < count - 1 && take((item) => item.score - 0.25 * repeat(item)));
    // The last place goes to a topic the reader has not opened, to avoid a bubble.
    const topics = new Set([...known.map((item) => byId.get(item.id).topic), ...picks.map((item) => item.story.topic)]);
    const other = take((item) => item.fresh + (topics.has(item.story.topic) ? -1 : 0));
    if (other) other.different = !topics.has(other.story.topic);
    return picks;
  };

  const section = document.querySelector('[data-picks]');
  if (!section) return;
  const text = section.dataset;
  const heading = section.querySelector('h2');
  const note = section.querySelector('[role=status]');
  const button = section.querySelector('button');
  const list = section.querySelector('.picks__stories');
  const original = { heading: heading.textContent, note: note.textContent, cards: [...list.children] };
  if (!original.cards.length) return;

  const card = ({ story, because, different }) => {
    const item = original.cards[0].cloneNode(true);
    const image = item.querySelector('img');
    if (image) {
      image.src = story.card; image.srcset = `${story.small} 400w, ${story.card} 800w`;
      image.alt = story.alt; image.lang = story.language;
    }
    const link = item.querySelector('h3 a');
    link.textContent = story.title; link.href = story.url; link.parentElement.lang = story.language;
    const lead = item.querySelector('.card__lead');
    lead.textContent = story.lead; lead.lang = story.language;
    const time = item.querySelector('time');
    time.textContent = story.date; time.dateTime = new Date(story.created * 1000).toISOString();
    item.querySelector('.meta span').textContent = story.topicName;
    const why = different ? text.different : because && `${text.because} “${because.title}”`;
    if (why) {
      const reason = document.createElement('p');
      reason.className = 'reason'; reason.textContent = why;
      item.append(reason);
    }
    return item;
  };

  const show = async () => {
    const history = read();
    button.textContent = history ? text.turnOff : text.turnOn;
    note.textContent = history ? text.noteOn : original.note;
    let picks = [];
    if (history?.length) {
      try {
        const { stories } = await (await fetch(text.picks)).json();
        picks = rank(stories, history, text.shown.split(',').map(Number), original.cards.length);
      } catch { /* Keep the general picks when the list cannot be loaded. */ }
    }
    heading.textContent = picks.length ? text.titleOn : original.heading;
    list.replaceChildren(...(picks.length ? picks.map(card) : original.cards));
  };

  button.addEventListener('click', () => {
    if (read()) localStorage.removeItem(KEY); else write([]);
    show();
  });
  // Runs again when the reader comes back with the browser's Back button.
  addEventListener('pageshow', () => { section.querySelector('.picks__control').hidden = false; show(); });
})();
