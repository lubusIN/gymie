@props([
    'variables' => [],
])

<div
    x-data="{
        getCursorState() {
            const form = this.$el.closest('form') ?? document.body;
            form._gymieTemplateCursor ??= {
                lastTarget: 'body',
                subjectStart: null,
                subjectEnd: null,
            };

            return form._gymieTemplateCursor;
        },
        init() {
            const form = this.$el.closest('form');
            if (! form || form._gymieTemplateCursorBound) {
                return;
            }
            form._gymieTemplateCursorBound = true;

            const recordSubjectSelection = (input) => {
                const state = this.getCursorState();
                state.lastTarget = 'subject';
                state.subjectStart = input.selectionStart ?? input.value.length;
                state.subjectEnd = input.selectionEnd ?? input.value.length;
            };

            form.addEventListener('focusin', (event) => {
                const target = event.target;
                if (! (target instanceof HTMLElement)) {
                    return;
                }

                if (target.matches('[data-template-field=\'subject\']')) {
                    recordSubjectSelection(target);
                } else if (target.closest('[data-template-field=\'body\']')) {
                    this.getCursorState().lastTarget = 'body';
                }
            });

            for (const eventName of ['keyup', 'mouseup', 'select', 'input']) {
                form.addEventListener(eventName, (event) => {
                    const target = event.target;
                    if (target instanceof HTMLInputElement && target.matches('[data-template-field=\'subject\']')) {
                        recordSubjectSelection(target);
                    }
                });
            }
        },
        insertVariable(token) {
            const form = this.$el.closest('form') ?? document;
            const state = this.getCursorState();

            if (state.lastTarget === 'subject') {
                const subjectInput = form.querySelector('[data-template-field=\'subject\']');
                if (subjectInput instanceof HTMLInputElement) {
                    const value = subjectInput.value ?? '';
                    const start = state.subjectStart ?? value.length;
                    const end = state.subjectEnd ?? start;

                    subjectInput.focus({ preventScroll: true });
                    subjectInput.setSelectionRange(start, end);

                    if (! document.execCommand || ! document.execCommand('insertText', false, token)) {
                        subjectInput.setRangeText(token, start, end, 'end');
                        subjectInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }

                    const nextCaret = start + token.length;
                    state.subjectStart = nextCaret;
                    state.subjectEnd = nextCaret;

                    return;
                }
            }

            const bodyWrapper = form.querySelector('[data-template-field=\'body\']');
            const cmElement = bodyWrapper?.querySelector('.CodeMirror');
            const cm = cmElement?.CodeMirror;

            if (cm) {
                cm.focus();
                cm.replaceSelection(token, 'end');

                return;
            }

            const textarea = bodyWrapper?.querySelector('textarea');
            if (textarea instanceof HTMLTextAreaElement) {
                const value = textarea.value ?? '';
                const start = textarea.selectionStart ?? value.length;
                const end = textarea.selectionEnd ?? start;

                textarea.focus({ preventScroll: true });
                textarea.setSelectionRange(start, end);

                if (! document.execCommand || ! document.execCommand('insertText', false, token)) {
                    textarea.setRangeText(token, start, end, 'end');
                    textarea.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
        },
    }"
    class="space-y-2"
>
    <div class="text-sm font-medium text-gray-950 dark:text-white">
        {{ __('app.communication.fields.variables') }}
    </div>

    @if ($variables !== [])
        <div class="flex flex-wrap gap-1.5" role="group" aria-label="{{ __('app.communication.fields.variables') }}">
            @foreach ($variables as $variable)
                @php
                    $token = '{{ ' . $variable . ' }}';
                @endphp
                <button
                    type="button"
                    x-on:click="insertVariable(@js($token))"
                    aria-label="{{ __('app.communication.insert_variable', ['variable' => $token]) }}"
                    class="inline-flex items-center rounded-md border border-gray-300 bg-white px-2 py-0.5 font-mono text-xs font-medium text-gray-700 transition hover:border-gray-400 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-600 focus-visible:ring-offset-1 dark:border-white/15 dark:bg-gray-900 dark:text-gray-200 dark:hover:border-white/25 dark:hover:bg-white/5"
                >
                    {{ $token }}
                </button>
            @endforeach
        </div>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            {{ __('app.communication.variables_insert_help') }}
        </p>
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('app.communication.select_event_for_variables') }}
        </p>
    @endif
</div>
