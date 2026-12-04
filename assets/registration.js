(function($) {
    'use strict';

    $(document).ready(function() {
        let $form = $('#avpvh-profile-form');
        if ($form.length === 0) {
            $form = $('#avpvh-registration-form');
        }

        if ($form.length === 0) {
            return;
        }

        const $submit = $form.find('button[type="submit"]');
        let initialData = $form.serialize();

        function updateSubmitState() {
            $submit.prop('disabled', $form.hasClass('loading') || $form.serialize() === initialData);
        }

        // A member picked as emergency contact brings their own name, phone
        // and address, so the typed-in fields are hidden meanwhile.
        $form.on('change', '#emergency_member_id', function() {
            $form.find('.avpvh-emergency-manual').prop('hidden', this.value !== '');
        });

        updateSubmitState();
        $form.on('input change', updateSubmitState);

        // Handle form submission
        $form.on('submit', function(e) {
            e.preventDefault();
            if ($form.serialize() === initialData) {
                return;
            }
            submitForm();
        });

        function submitForm() {
            const originalText = $submit.text();

            var configEl = document.getElementById('avpvh-registration-config');
            var config = {};
            if (configEl && configEl.textContent) {
                try {
                    config = JSON.parse(configEl.textContent);
                } catch (e) {}
            }
            var strings = config.strings || {};
            var savingText = strings.saving || 'Bezig met opslaan...';
            var successText = strings.success || 'Profiel succesvol bijgewerkt!';
            var errorText = strings.error || 'Er is een fout opgetreden.';
            var failedText = strings.failed || 'Opslaan van het profiel is mislukt. Probeer het opnieuw.';

            $submit.prop('disabled', true).text(savingText);
            $form.addClass('loading');

            const formData = new FormData($form[0]);
            formData.append('action', 'avpvh_save_member_profile');

            var ajaxUrl = config.ajaxUrl || (typeof avpvhRegistration !== 'undefined' ? avpvhRegistration.ajaxUrl : '') || (typeof ajaxurl !== 'undefined' ? ajaxurl : '/wp-admin/admin-ajax.php');

            $.ajax({
                type: 'POST',
                url: ajaxUrl,
                data: formData,
                processData: false,
                contentType: false,
                success: function(response) {
                    var data = response.data || {};
                    var message = typeof data === 'string' ? data : (data.message || '');
                    if (response.success && data.warning) {
                        // Saved, but something still needs the member's attention:
                        // no reload, so the message and the field stay in view.
                        initialData = $form.serialize();
                        showMessage('warning', message, data.field);
                    } else if (response.success) {
                        initialData = $form.serialize();
                        showMessage('success', message || successText);
                        setTimeout(function() {
                            location.reload();
                        }, 2000);
                    } else {
                        showMessage('error', message || errorText, data.field);
                    }
                },
                error: function() {
                    showMessage('error', failedText);
                },
                complete: function() {
                    $submit.text(originalText);
                    $form.removeClass('loading');
                    updateSubmitState();
                }
            });
        }

        // The message sits just above the save button, where the member is
        // looking after clicking it, and is scrolled into view. An error or
        // warning stays until the next save; only a success fades. With a
        // field name, that field's section opens and the field is marked.
        function showMessage(type, message, field) {
            $form.find('.success-message, .error-message, .warning-message').remove();
            const $message = $('<div>')
                .addClass(type + '-message')
                .attr('role', type === 'success' ? 'status' : 'alert')
                .text(message)
                .insertBefore($submit);
            if (type === 'success') {
                setTimeout(function() {
                    $message.fadeOut(function() {
                        $(this).remove();
                    });
                }, 5000);
            }
            const $field = field ? $form.find('[name="' + field + '"]') : $();
            if ($field.length === 0) {
                $message[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            const $section = $field.parents('fieldset').last();
            if ($section.hasClass('avpvh-collapsed')) {
                $section.children('legend').trigger('click');
            }
            $field.addClass('avpvh-field-error').attr('aria-invalid', 'true');
            $field[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
            $field.trigger('focus');
            $field.one('input', function() {
                $field.removeClass('avpvh-field-error').removeAttr('aria-invalid');
            });
        }

        // Keep the consent and newsletter save buttons disabled until a
        // checkbox is changed (except when directory consent isn't granted
        // yet, where "Voorkeuren opslaan" itself grants consent).
        $('.avpvh-newsletter-consent form, .avpvh-directory-consent form').each(function() {
            var $f = $(this);
            if ($f.closest('.avpvh-directory-consent').length && $f.find('button[value="declined"]').length === 0) {
                return;
            }
            var $btn = $f.find('button.button-primary');
            var init = $f.serialize();
            var sync = function() {
                $btn.prop('disabled', $f.serialize() === init);
            };
            sync();
            $f.on('change', sync);
        });
    });

    // Profile sections: every top-level fieldset is a section that folds
    // open and shut the same way. The first one starts open, the rest
    // closed, so everyone sees the same page; a section with a save notice
    // or the one named in the URL hash (e.g. #lidmaatschap) opens too.
    // A bar above the sections jumps to one and opens it.
    $(document).ready(function() {
        var $root = $('.avpvh-member-profile-form').first();
        if ($root.length === 0) {
            return;
        }

        // Shortcodes placed after [avpvh_member_profile] on the profile page
        // (photo shares from avpvh-gallery, balance from avpvh-bookkeeping)
        // render as sibling divs with an h2/h3 heading; fold them into the
        // profile card as fieldsets so they behave like the other sections.
        $('.avpvh-gallery-shares, .avbk-balance').each(function() {
            var $block = $(this);
            if ($block.closest($root).length) {
                return;
            }
            var $heading = $block.children('h2, h3').first();
            if ($heading.length === 0) {
                return;
            }
            var $fieldset = $('<fieldset></fieldset>')
                .attr('class', $block.attr('class'))
                .attr('id', $block.attr('id'));
            $('<legend></legend>').text($.trim($heading.text())).appendTo($fieldset);
            $heading.remove();
            $fieldset.append($block.contents());
            $fieldset.find('> table').wrap('<div class="avpvh-audit-table-wrap"></div>');
            $block.remove();
            $root.append($fieldset);
        });

        var $sections = $root.find('fieldset').filter(function() {
            return $(this).children('legend').length > 0 && $(this).parent().closest('fieldset').length === 0;
        });
        if ($sections.length === 0) {
            return;
        }

        try {
            Object.keys(window.localStorage).forEach(function(key) {
                if (key.indexOf('avpvh-profile-collapsed:') === 0) {
                    window.localStorage.removeItem(key);
                }
            });
        } catch (e) {
            // Storage disabled — nothing left over to clean up.
        }

        var chevron = '<svg class="avpvh-section-chevron" viewBox="0 0 12 12" width="12" height="12" aria-hidden="true" focusable="false"><path d="M2.5 4.5 6 8l3.5-3.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
        var usedIds = {};

        function slug(text) {
            var base = 'sectie-' + text.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
            var id = base;
            var n = 2;
            while (usedIds[id] || (document.getElementById(id) && !$sections.is('#' + id))) {
                id = base + '-' + n;
                n++;
            }
            usedIds[id] = true;
            return id;
        }

        // Short "value · value · value" line shown in a closed section's bar,
        // from the section's own filled-in fields (only the plain field grids).
        function summary($fieldset) {
            if (!$fieldset.hasClass('avpvh-fields-grid')) {
                return '';
            }
            var parts = [];
            $fieldset.find('input[type=text], input[type=email], input[type=tel], input[type=date], select').each(function() {
                if ($(this).closest('[hidden]').length) {
                    return;
                }
                var value = this.tagName === 'SELECT'
                    ? (this.value ? $(this).find('option:selected').text() : '')
                    : this.value;
                value = $.trim(value || '');
                if (value !== '' && parts.length < 3) {
                    parts.push(value);
                }
            });
            return parts.join(' · ');
        }

        function setOpen($fieldset, open) {
            $fieldset.toggleClass('avpvh-collapsed', !open);
            $fieldset.children('legend').attr('aria-expanded', open ? 'true' : 'false');
            $fieldset.find('> legend .avpvh-section-summary').text(open ? '' : summary($fieldset));
        }

        var $nav = $('<nav class="avpvh-profile-nav"></nav>').attr('aria-label', 'Profielonderdelen');
        var $links = $('<ul class="avpvh-profile-nav__links"></ul>').appendTo($nav);

        $sections.each(function(index) {
            var $fieldset = $(this);
            var $legend = $fieldset.children('legend').first();
            var title = $.trim($legend.text());
            if (!this.id) {
                this.id = slug(title);
            }
            $legend.empty()
                .append($('<span class="avpvh-section-title"></span>').text(title))
                .append('<span class="avpvh-section-summary"></span>')
                .append(chevron)
                .attr({ role: 'button', tabindex: '0', 'aria-controls': this.id });

            $('<li></li>').append($('<a></a>').attr('href', '#' + this.id).text(title)).appendTo($links);

            var open = index === 0
                || $fieldset.find('.avpvh-identity-notice, .avbk-balance-notice').length > 0
                || window.location.hash === '#' + this.id;
            setOpen($fieldset, open);

            $legend.on('click', function() {
                setOpen($fieldset, $fieldset.hasClass('avpvh-collapsed'));
            });
            $legend.on('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    $legend.trigger('click');
                }
            });
        });

        var $all = $('<div class="avpvh-profile-nav__all"></div>').appendTo($nav);
        $('<button type="button" class="avpvh-profile-nav__button"></button>').text('Alles open').appendTo($all)
            .on('click', function() { $sections.each(function() { setOpen($(this), true); }); });
        $('<button type="button" class="avpvh-profile-nav__button"></button>').text('Alles dicht').appendTo($all)
            .on('click', function() { $sections.each(function() { setOpen($(this), false); }); });

        if ($sections.length > 1) {
            $nav.insertBefore($sections.first().closest($root.children()));
            var setNavHeight = function() {
                var top = Number.parseFloat(window.getComputedStyle($nav[0]).top) || 0;
                $root[0].style.setProperty('--avpvh-profile-nav-height', ($nav.outerHeight() + top) + 'px');
            };
            setNavHeight();
            $(window).on('resize', setNavHeight);
        }

        $nav.on('click', 'a', function(e) {
            var $target = $sections.filter(this.getAttribute('href'));
            e.preventDefault();
            setOpen($target, true);
            $target[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
            if (window.history.replaceState) {
                window.history.replaceState(null, '', this.getAttribute('href'));
            }
        });

        if (window.location.hash && $sections.filter(window.location.hash.replace(/[^#\w-]/g, '')).length) {
            $sections.filter(window.location.hash.replace(/[^#\w-]/g, ''))[0].scrollIntoView({ block: 'start' });
        }

        // A required field in a closed section would make the browser
        // refuse to submit without showing why — open it first.
        $root[0].addEventListener('invalid', function(e) {
            var $fieldset = $(e.target).closest($sections);
            if ($fieldset.hasClass('avpvh-collapsed')) {
                setOpen($fieldset, true);
            }
        }, true);
    });

})(jQuery);
