// Carosello: frecce, pallini, autoplay e swipe. Con effect "slide" l'indice viene dallo scroll; con "fade" dalla classe is-active.
// Eventi nc-slider:* e metodi goTo, next, prev, play, pause, current su root.ncSlider.
(function () {
  'use strict';

  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  // Emette un evento sul root; false se un listener lo ha annullato.
  function emit(root, name, detail, cancelable) {
    return root.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: !!cancelable, detail: detail || {} }));
  }

  function setup(root) {
    const track = root.querySelector('.nc-slider__track');
    const slides = [...root.querySelectorAll('.nc-slider__slide')];
    if (!track || slides.length === 0) {
      return null;
    }

    const prev = root.querySelector('.nc-slider__prev');
    const next = root.querySelector('.nc-slider__next');
    const toggle = root.querySelector('.nc-slider__toggle');
    const dots = [...root.querySelectorAll('.nc-slider__dot')];
    const fade = root.dataset.effect === 'fade';
    const loop = root.dataset.loop !== 'false';
    const pauseOnHover = root.dataset.pauseOnHover !== 'false';
    const autoplay = Math.min(30, Math.max(0, parseInt(root.dataset.autoplay, 10) || 0));
    const last = slides.length - 1;
    const behavior = reducedMotion ? 'auto' : 'smooth';

    let current = Math.max(0, slides.findIndex((slide) => slide.classList.contains('is-active')));
    let playing = autoplay > 0 && !reducedMotion;
    let held = false;
    let timer = 0;
    let frame = 0;
    // Slide verso cui lo scroll programmatico sta andando; -1 se nessuno.
    let scrollingTo = -1;

    const setActive = (index) => {
      current = index;
      slides.forEach((slide, n) => slide.classList.toggle('is-active', n === index));
      dots.forEach((dot, n) => {
        const on = n === index;
        dot.classList.toggle('is-active', on);
        if (on) {
          dot.setAttribute('aria-current', 'true');
        } else {
          dot.removeAttribute('aria-current');
        }
      });
      if (prev) {
        prev.disabled = !loop && index === 0;
      }
      if (next) {
        next.disabled = !loop && index === last;
      }
    };

    // Frecce, pallini, autoplay e metodi passano da qui: nessun evento se la slide è già attiva.
    // Allinea il track alla slide; lo scroll intermedio non produce change finché non si arriva qui.
    const snap = (index) => {
      if (fade) {
        return;
      }
      const offset = slides[index].getBoundingClientRect().left - track.getBoundingClientRect().left;
      if (offset !== 0) {
        scrollingTo = index;
      }
      track.scrollTo({ left: track.scrollLeft + offset, behavior });
    };

    // Frecce, pallini, autoplay e metodi passano da qui: sulla slide già attiva solo riallineamento, nessun evento.
    const select = (index) => {
      if (index === current) {
        snap(index);
        return false;
      }
      if (!emit(root, 'nc-slider:beforechange', { index, previous: current }, true)) {
        return false;
      }
      const previous = current;
      setActive(index);
      snap(index);
      emit(root, 'nc-slider:change', { index, previous });
      return true;
    };

    const step = (direction) => {
      const index = current + direction;
      if (loop) {
        return select((index + slides.length) % slides.length);
      }
      return index >= 0 && index <= last && select(index);
    };

    const updateToggle = () => {
      if (!toggle) {
        return;
      }
      toggle.setAttribute('aria-label', playing ? toggle.dataset.labelPause : toggle.dataset.labelPlay);
      toggle.querySelector('span').textContent = playing ? '❚❚' : '▶';
    };

    const sync = () => {
      clearTimeout(timer);
      if (playing && !held && autoplay > 0) {
        timer = setTimeout(tick, autoplay * 1000);
      }
    };

    const setPlaying = (value) => {
      playing = value;
      updateToggle();
      sync();
      if (autoplay > 0) {
        emit(root, value ? 'nc-slider:play' : 'nc-slider:pause', {});
      }
    };

    // Senza loop l'autoplay fa un giro, torna alla prima slide e si ferma.
    const tick = () => {
      if (!loop && current === last) {
        select(0);
        setPlaying(false);
        return;
      }
      step(1);
      sync();
    };

    if (!fade) {
      track.addEventListener('scroll', () => {
        if (frame) {
          return;
        }
        frame = requestAnimationFrame(() => {
          frame = 0;
          const left = track.getBoundingClientRect().left;
          let nearest = 0;
          let best = Infinity;
          slides.forEach((slide, n) => {
            const distance = Math.abs(slide.getBoundingClientRect().left - left);
            if (distance < best) {
              best = distance;
              nearest = n;
            }
          });
          if (scrollingTo !== -1) {
            // Scroll programmatico in corso: i passaggi intermedi non contano finché non si arriva alla slide richiesta.
            if (nearest !== scrollingTo) {
              return;
            }
            scrollingTo = -1;
          }
          if (nearest !== current) {
            // Lo scroll l'ha già fatto il browser: solo change, senza beforechange.
            const previous = current;
            setActive(nearest);
            emit(root, 'nc-slider:change', { index: nearest, previous });
          }
        });
      }, { passive: true });
      // Una nuova interazione dell'utente annulla lo scroll programmatico in corso.
      const userScroll = () => {
        scrollingTo = -1;
      };
      track.addEventListener('pointerdown', userScroll, { passive: true });
      track.addEventListener('touchstart', userScroll, { passive: true });
      track.addEventListener('wheel', userScroll, { passive: true });
      // Fine dello scroll o tasti: se il browser si è fermato prima della slide, lo scroll torna a contare.
      for (const type of ['scrollend', 'keydown']) track.addEventListener(type, userScroll, { passive: true });
    }

    if (prev) {
      prev.addEventListener('click', () => step(-1));
    }
    if (next) {
      next.addEventListener('click', () => step(1));
    }
    dots.forEach((dot, n) => dot.addEventListener('click', () => select(n)));

    if (toggle) {
      toggle.addEventListener('click', () => setPlaying(!playing));
    }

    if (autoplay > 0 && pauseOnHover) {
      const hold = (value) => {
        held = value;
        sync();
      };
      root.addEventListener('pointerenter', () => hold(true));
      root.addEventListener('pointerleave', () => hold(false));
      root.addEventListener('focusin', () => hold(true));
      root.addEventListener('focusout', (event) => {
        if (!root.contains(event.relatedTarget)) {
          hold(false);
        }
      });
    }

    setActive(current);
    updateToggle();
    sync();

    root.ncSlider = {
      goTo: (index) => Number.isInteger(index) && index >= 0 && index <= last && select(index),
      next: () => step(1),
      prev: () => step(-1),
      play: () => {
        if (autoplay === 0 || playing) {
          return false;
        }
        setPlaying(true);
        return true;
      },
      pause: () => {
        if (autoplay === 0 || !playing) {
          return false;
        }
        setPlaying(false);
        return true;
      },
      current: () => current,
    };
    emit(root, 'nc-slider:ready', {}, false);
    return root.ncSlider;
  }

  if (typeof module !== 'undefined') module.exports = { setup };
  if (typeof document !== 'undefined') {
    for (const root of document.querySelectorAll('.nc-slider')) setup(root);
  }
})();
