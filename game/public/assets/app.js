(function () {
  'use strict';

  document.querySelectorAll('[data-match-replay]').forEach(function (replay) {
    const controls = replay.querySelector('[data-replay-controls]');
    const clock = replay.querySelector('[data-replay-clock]');
    const commentary = replay.querySelector('[data-replay-commentary]');
    const homeScore = replay.querySelector('[data-replay-home-score]');
    const awayScore = replay.querySelector('[data-replay-away-score]');
    const scrubber = replay.querySelector('[data-replay-scrubber]');
    const playButton = replay.querySelector('[data-replay-play]');
    const pauseButton = replay.querySelector('[data-replay-pause]');
    const halfTimeButton = replay.querySelector('[data-replay-half-time]');
    const fullTimeButton = replay.querySelector('[data-replay-full-time]');
    const events = Array.from(replay.querySelectorAll('[data-replay-event]'));
    const endMinute = Math.max(1, Number(replay.dataset.endMinute) || 90);
    const homeName = replay.dataset.homeName || 'Home';
    const awayName = replay.dataset.awayName || 'Away';
    let minute = 0;
    let speed = 1;
    let playing = false;
    let previousFrame = null;
    let frameId = null;

    function update(nextMinute) {
      minute = Math.max(0, Math.min(endMinute, nextMinute));
      let currentHomeScore = 0;
      let currentAwayScore = 0;
      let latestEvent = null;

      events.forEach(function (event) {
        const hasOccurred = Number(event.dataset.minute || 0) <= minute;
        event.hidden = !hasOccurred;
        if (hasOccurred) {
          currentHomeScore = Number(event.dataset.homeScore || 0);
          currentAwayScore = Number(event.dataset.awayScore || 0);
          if (latestEvent) {
            latestEvent.removeAttribute('aria-current');
          }
          latestEvent = event;
          event.setAttribute('aria-current', 'step');
        } else {
          event.removeAttribute('aria-current');
        }
      });

      homeScore.textContent = String(currentHomeScore);
      awayScore.textContent = String(currentAwayScore);
      const shownMinute = Math.floor(minute);
      const isFullTime = minute >= endMinute;
      const latestType = latestEvent ? latestEvent.dataset.replayType : '';
      const isHalfTime = shownMinute === 45 && latestType === 'half_time';
      clock.textContent = isFullTime ? shownMinute + '′ · Full time' : (isHalfTime ? '45′ · Half-time' : shownMinute + '′' + (shownMinute === 0 ? ' · Kick-off' : ''));
      scrubber.value = String(shownMinute);
      scrubber.setAttribute('aria-valuetext', shownMinute + (shownMinute === 1 ? ' minute' : ' minutes'));

      if (isFullTime) {
        commentary.textContent = 'Full time — ' + homeName + ' ' + currentHomeScore + '–' + currentAwayScore + ' ' + awayName + '.';
      } else if (latestEvent) {
        const eventMinute = Number(latestEvent.dataset.minute || 0);
        commentary.textContent = latestType === 'half_time' && shownMinute > 45
          ? shownMinute + '′ — The second half is underway.'
          : eventMinute + '′ — ' + latestEvent.querySelector('[data-replay-copy]').textContent;
      } else {
        commentary.textContent = 'Kick-off — follow the recorded Match events.';
      }
    }

    function stop() {
      playing = false;
      previousFrame = null;
      if (frameId !== null) {
        window.cancelAnimationFrame(frameId);
        frameId = null;
      }
      playButton.disabled = false;
      pauseButton.disabled = true;
    }

    function advance(now) {
      if (!playing) {
        return;
      }
      if (previousFrame === null) {
        previousFrame = now;
      }
      const elapsed = Math.min(0.25, Math.max(0, (now - previousFrame) / 1000));
      previousFrame = now;
      update(minute + elapsed * speed * 6);
      if (minute >= endMinute) {
        stop();
        return;
      }
      frameId = window.requestAnimationFrame(advance);
    }

    playButton.addEventListener('click', function () {
      if (minute >= endMinute) {
        update(0);
      }
      playing = true;
      previousFrame = null;
      playButton.disabled = true;
      pauseButton.disabled = false;
      frameId = window.requestAnimationFrame(advance);
    });

    pauseButton.addEventListener('click', stop);
    halfTimeButton.addEventListener('click', function () {
      stop();
      update(Math.min(45, endMinute));
    });
    fullTimeButton.addEventListener('click', function () {
      stop();
      update(endMinute);
    });
    scrubber.addEventListener('input', function () {
      stop();
      update(Number(scrubber.value));
    });

    replay.querySelectorAll('[data-replay-speed]').forEach(function (button) {
      button.addEventListener('click', function () {
        speed = Number(button.dataset.replaySpeed) || 1;
        replay.querySelectorAll('[data-replay-speed]').forEach(function (candidate) {
          candidate.setAttribute('aria-pressed', candidate === button ? 'true' : 'false');
        });
      });
    });

    update(0);
    controls.hidden = false;
  });
}());
