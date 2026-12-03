(function () {
    function initConfirmImportReview() {
        const form = document.getElementById('confirmYanaImport');
        if (!form) return;
        const button = document.getElementById('confirmYanaImportButton');
        const notice = document.getElementById('lto-review-concurrency-alert');
        const message = document.getElementById('lto-review-concurrency-message');
        const loading = document.getElementById('confirm-import-loading-modal');
        const progressItem = document.getElementById('confirmImportProgressItem');
        const progressBar = document.getElementById('confirmImportProgressBar');
        const progressPercent = document.getElementById('confirmImportProgressPercent');
        const progressStatus = document.getElementById('confirmImportProgressStatus');
        const progressMessage = document.getElementById('confirmImportLoadingText');
        const progressSpinner = document.getElementById('confirmImportLoadingSpinner');

        const PROGRESS_TICK_MS = 45;
        const WAITING_CURVE = [
            [40, 0.75, 0.35],
            [75, 0.5, 0.3],
            [90, 0.25, 0.2],
            [95, 0.1, 0.1],
            [98, 0.04, 0.05],
            [98.7, 0.02, 0.03],
        ];
        const defaultMessage = progressMessage ? progressMessage.textContent : 'Please wait while your vehicle information is saved.';
        let conflict = '';
        let submitting = false;
        let progressValue = 1;
        let stopProgressRunner = null;
        let finishTimer = null;
        let releaseImportKeepAlive = null;

        function bgLoading() {
            return typeof window !== 'undefined' ? window.GLSBackgroundLoading : null;
        }

        function scheduleTimeout(callback, delay) {
            const helper = bgLoading();
            if (typeof helper?.setTimeout === 'function') {
                return { bg: true, id: helper.setTimeout(callback, delay) };
            }
            const fn = typeof window.setTimeout === 'function' ? window.setTimeout.bind(window) : setTimeout;
            return { bg: false, id: fn(callback, delay) };
        }

        function cancelTimeout(handle) {
            if (!handle) return;
            if (handle.bg) {
                bgLoading()?.clearTimeout?.(handle.id);
                return;
            }
            const fn = typeof window.clearTimeout === 'function' ? window.clearTimeout.bind(window) : clearTimeout;
            fn(handle.id);
        }

        function advanceWaitingProgress(currentValue, elapsedSteps) {
            const helper = bgLoading();
            if (typeof helper?.advanceCurve === 'function') {
                return helper.advanceCurve(currentValue, elapsedSteps, WAITING_CURVE, 98.8);
            }
            let value = currentValue;
            let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
            while (remaining > 0 && value < 98.7) {
                const fraction = Math.min(1, remaining);
                let step = 0;
                for (let i = 0; i < WAITING_CURVE.length; i++) {
                    if (value < WAITING_CURVE[i][0]) {
                        step = WAITING_CURVE[i][1] + Math.random() * WAITING_CURVE[i][2];
                        break;
                    }
                }
                if (step <= 0) break;
                value = Math.min(98.8, value + step * fraction);
                remaining -= fraction;
            }
            return value;
        }

        function startBackgroundInterval(callback, delayMs) {
            const helper = bgLoading();
            if (typeof helper?.createInterval === 'function') {
                return helper.createInterval(callback, delayMs);
            }
            let stopped = false;
            let lastAt = Date.now();
            const setInt = typeof window.setInterval === 'function' ? window.setInterval.bind(window) : setInterval;
            const clearInt = typeof window.clearInterval === 'function' ? window.clearInterval.bind(window) : clearInterval;
            const dispatch = fromVisibility => {
                if (stopped) return;
                const current = Date.now();
                const rawElapsed = Math.max(0, current - lastAt);
                const elapsedMs = (!fromVisibility && rawElapsed === 0) ? delayMs : rawElapsed;
                if (fromVisibility && elapsedMs <= 0) return;
                lastAt = current;
                callback({ elapsedMs, elapsedSteps: elapsedMs / delayMs, now: current, fromVisibility });
            };
            const id = setInt(() => dispatch(false), delayMs);
            const onVisibility = () => { if (typeof document === 'undefined' || !document.hidden) dispatch(true); };
            const onFocus = () => dispatch(true);
            document?.addEventListener?.('visibilitychange', onVisibility);
            window?.addEventListener?.('focus', onFocus);
            return () => {
                if (stopped) return;
                stopped = true;
                clearInt(id);
                document?.removeEventListener?.('visibilitychange', onVisibility);
                window?.removeEventListener?.('focus', onFocus);
            };
        }

        function endImportKeepAlive() {
            if (releaseImportKeepAlive) {
                const release = releaseImportKeepAlive;
                releaseImportKeepAlive = null;
                release();
            }
        }

        function updateButton() {
            if (button) button.disabled = submitting || Boolean(conflict);
        }

        function clearProgressRunner() {
            if (stopProgressRunner) {
                const stop = stopProgressRunner;
                stopProgressRunner = null;
                stop();
            }
        }

        function clearTimers() {
            clearProgressRunner();
            if (finishTimer) {
                cancelTimeout(finishTimer);
                finishTimer = null;
            }
        }

        function setProgressDisplay(value) {
            progressValue = Math.max(1, Math.min(100, value));
            const displayValue = Math.floor(progressValue);
            if (progressBar) {
                progressBar.value = displayValue;
                progressBar.setAttribute('value', String(displayValue));
            }
            if (progressPercent) {
                progressPercent.textContent = displayValue + '%';
            }
        }

        function setProgressState(state, statusText, descText) {
            if (progressItem) progressItem.dataset.uploadState = state;
            if (progressStatus && typeof statusText === 'string') {
                progressStatus.textContent = statusText;
            }
            if (progressMessage && typeof descText === 'string') {
                progressMessage.textContent = descText;
            }
            if (progressSpinner) {
                progressSpinner.hidden = state === 'saved' || state === 'error';
            }
        }

        function openLoadingModal() {
            setProgressDisplay(1);
            setProgressState('uploading', 'Importing vehicle records…', defaultMessage);
            if (!loading) return;
            if (typeof loading.showModal === 'function') {
                if (!loading.open) loading.showModal();
            } else {
                loading.classList.add('is-active');
            }
        }

        function closeLoadingModal() {
            clearTimers();
            endImportKeepAlive();
            if (loading?.open) loading.close();
            loading?.classList.remove('is-active');
            setProgressDisplay(1);
            setProgressState('uploading', 'Importing vehicle records…', defaultMessage);
        }

        async function checkActivity() {
            if (!form.dataset.importActivityUrl || submitting) return;
            try {
                const response = await fetch(form.dataset.importActivityUrl, {
                    headers: { Accept: 'application/json' },
                    glsLoading: false,
                });
                if (!response.ok) return;
                const data = await response.json();
                const hadConflict = Boolean(conflict);
                conflict = data.in_conflict && data.conflict
                    ? (data.conflict.user_name || 'Another user') + ' is ' + (data.conflict.action || 'importing') + ' vehicle records in ' + (data.area || 'your area') + '. Please wait until they finish.'
                    : '';
                if (message) message.textContent = conflict;
                if (notice) notice.hidden = !conflict;
                if (conflict && !hadConflict && notice) {
                    globalThis.window?.GLSViewSnap?.snap?.(notice, { block: 'center' });
                }
                updateButton();
            } catch (_) {
                // The server checks the area lock again when confirming the import.
            }
        }

        function handleImportError(errorMessage, redirectUrl) {
            clearTimers();
            setProgressState('error', errorMessage || 'Import failed · save not confirmed', 'Unable to complete the vehicle import.');
            if (redirectUrl) {
                finishTimer = scheduleTimeout(() => {
                    endImportKeepAlive();
                    window.location.assign(redirectUrl);
                }, 750);
                return;
            }
            finishTimer = scheduleTimeout(() => {
                closeLoadingModal();
                submitting = false;
                form.removeAttribute('aria-busy');
                if (errorMessage && message && notice) {
                    message.textContent = errorMessage;
                    notice.hidden = false;
                    if (globalThis.window?.GLSViewSnap?.snap) globalThis.window.GLSViewSnap.snap(notice, { block: 'center' });
                    else notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                updateButton();
                checkActivity();
            }, 1200);
        }

        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            event.preventDefault();
            if (submitting || conflict) {
                if (conflict && notice) {
                    if (globalThis.window?.GLSViewSnap?.snap) globalThis.window.GLSViewSnap.snap(notice, { block: 'center' });
                    else notice.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                return;
            }
            submitting = true;
            updateButton();
            form.setAttribute('aria-busy', 'true');
            openLoadingModal();
            if (typeof bgLoading()?.keepAlive === 'function') {
                endImportKeepAlive();
                releaseImportKeepAlive = bgLoading().keepAlive();
            }

            let serverResult = null;
            let completing = false;

            stopProgressRunner = startBackgroundInterval(({ elapsedSteps }) => {
                if (completing) return;

                if (serverResult && serverResult.ok) {
                    // Advance at 1% per 45ms of real elapsed time so background tabs finish at full speed.
                    const nextValue = Math.min(100, progressValue + Math.max(0, elapsedSteps));
                    setProgressDisplay(nextValue);

                    if (nextValue >= 100) {
                        completing = true;
                        clearProgressRunner();
                        setProgressDisplay(100);
                        setProgressState('saved', 'Saved', 'Vehicle records imported successfully. Redirecting…');
                        finishTimer = scheduleTimeout(() => {
                            endImportKeepAlive();
                            window.location.assign(serverResult.redirect || '/lto');
                        }, 650);
                    } else if (nextValue >= 45 && progressItem?.dataset.uploadState !== 'processing') {
                        setProgressState('processing', 'Checking and saving…');
                    }
                    return;
                }

                // While waiting for the server response, advance along the easing curve using elapsed wall-clock time.
                const nextValue = advanceWaitingProgress(progressValue, elapsedSteps);
                if (nextValue > progressValue) {
                    setProgressDisplay(nextValue);
                    if (nextValue >= 45 && progressItem?.dataset.uploadState !== 'processing') {
                        setProgressState('processing', 'Checking and saving…');
                    }
                }
            }, PROGRESS_TICK_MS);

            fetch(form.action, {
                method: (form.method || 'POST').toUpperCase(),
                body: new FormData(form),
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
                glsLoading: false,
            })
                .then(async response => {
                    const contentType = response.headers.get('content-type') || '';
                    if (!contentType.includes('application/json')) {
                        if (response.redirected && response.url) {
                            serverResult = { ok: true, redirect: response.url };
                            return;
                        }
                        throw new Error('Unexpected response from server. Please reload and try again.');
                    }

                    const data = await response.json();
                    if (response.ok && data && data.ok !== false) {
                        serverResult = {
                            ok: true,
                            redirect: data.redirect || '/lto',
                        };
                        return;
                    }

                    const validationError = data?.errors
                        ? Object.values(data.errors).flat()[0]
                        : null;
                    handleImportError(
                        validationError || data?.message || 'Import failed · save not confirmed',
                        data?.redirect || null
                    );
                })
                .catch(error => {
                    handleImportError(
                        error?.message || 'Import failed · please check your connection and try again.',
                        null
                    );
                });
        });

        loading?.addEventListener('cancel', event => event.preventDefault());

        window.addEventListener('pageshow', event => {
            if (!event.persisted && submitting) return;
            submitting = false;
            form.removeAttribute('aria-busy');
            closeLoadingModal();
            updateButton();
            checkActivity();
        });
        window.addEventListener('focus', checkActivity);
        const activityInterval = setInterval(checkActivity, 10000);
        window.addEventListener('pagehide', () => {
            clearInterval(activityInterval);
            clearTimers();
            endImportKeepAlive();
        });
        checkActivity();
    }

    function initUnmatchedVariantsModal() {
        const modal = document.getElementById('unmatchedVariantsModal');
        if (!modal) return;
        const openers = document.querySelectorAll ? Array.from(document.querySelectorAll('[data-open-unmatched-modal]')) : [];
        const closers = modal.querySelectorAll ? Array.from(modal.querySelectorAll('[data-close-unmatched-modal]')) : [];
        const closeButton = document.getElementById('closeUnmatchedVariantsModal') || closers[0] || null;
        let lastOpener = null;

        function openModal(trigger) {
            lastOpener = trigger || document.activeElement || null;
            modal.hidden = false;
            modal.style.display = 'flex';
            closeButton?.focus?.();
        }

        function closeModal() {
            modal.hidden = true;
            modal.style.display = 'none';
            lastOpener?.focus?.();
        }

        openers.forEach(button => {
            button.addEventListener('click', () => openModal(button));
        });

        closers.forEach(button => {
            button.addEventListener('click', closeModal);
        });

        modal.addEventListener('click', event => {
            if (event.target === modal) {
                closeModal();
            }
        });

        modal.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeModal();
            }
        });
    }

    function initAll() {
        initConfirmImportReview();
        initUnmatchedVariantsModal();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll, { once: true });
    } else {
        initAll();
    }
}());
