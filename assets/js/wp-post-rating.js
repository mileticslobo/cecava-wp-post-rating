(function ($) {
  $(function () {
    function disableButtons($wrapper) {
      $wrapper.attr('data-voted', '1');
      $wrapper.find('.wpr-btn').prop('disabled', true);
    }

    function updateCounts($wrapper, data) {
      if (!data) {
        return;
      }

      $wrapper.find('[data-count="up"]').text(data.up);
      $wrapper.find('[data-count="down"]').text(data.down);
      const total = data.total || data.up + data.down;
      const approval = total ? Math.round((data.up / total) * 100) : 0;
      $wrapper.find('.wpr-rating__summary').text(formatApproval(approval));
    }

    function formatApproval(value) {
      const template =
        (wprSettings && wprSettings.summaryFormat) ||
        'Approval rating: %d%%';
      return template
        .replace('%d', value)
        .replace('%s', value)
        .replace('%%', '%');
    }

    $(document).on('click', '.wpr-rating .wpr-btn', function () {
      const $btn = $(this);
      const $wrapper = $btn.closest('.wpr-rating');

      if ('1' === $wrapper.attr('data-voted')) {
        window.alert(wprSettings.alreadyVoted);
        return;
      }

      const postId = $wrapper.data('post-id');
      const voteType = $btn.data('vote');

      $btn.prop('disabled', true);

      $.post(wprSettings.ajaxUrl, {
        action: 'wpr_submit_vote',
        security: wprSettings.nonce,
        postId,
        voteType,
      })
        .done(function (response) {
          if (!response.success) {
            throw new Error(response.data?.message || 'Error');
          }
          disableButtons($wrapper);
          updateCounts($wrapper, response.data);
          window.alert(wprSettings.voteRecorded);
        })
        .fail(function (jqXhr) {
          const message = jqXhr.responseJSON?.data?.message || 'Error';
          window.alert(message);
          $btn.prop('disabled', false);
        });
    });

    if (!wprSettings.contactEnabled) {
      return;
    }

    const $modal = $('#wpr-contact-modal');
    if (!$modal.length) {
      return;
    }

    function closeModal() {
      $modal.removeClass('is-open').attr('aria-hidden', 'true');
      $modal.removeAttr('data-post-id data-post-title');
    }

    function syncCf7Fields(post) {
      const $forms = $modal.find('.wpr-contact-shortcode form');
      if (!$forms.length) {
        return;
      }

      $forms.each(function () {
        const $form = $(this);
        let $postIdField =
          $form.find('input[name="wpr_post_id"]').first();
        let $postTitleField =
          $form.find('input[name="wpr_post_title"]').first();

        if (!$postIdField.length) {
          $postIdField = $(
            '<input>',
            {
              type: 'hidden',
              name: 'wpr_post_id',
              id: 'wpr-post-id',
            }
          ).appendTo($form);
        }

        if (!$postTitleField.length) {
          $postTitleField = $(
            '<input>',
            {
              type: 'hidden',
              name: 'wpr_post_title',
              id: 'wpr-post-title',
            }
          ).appendTo($form);
        }

        $postIdField.val(post.postId || '');
        $postTitleField.val(post.postTitle || '');
      });
    }

    function openModal(post) {
      $modal.attr('data-post-id', post.postId || '');
      $modal.attr('data-post-title', post.postTitle || '');
      $modal.addClass('is-open').attr('aria-hidden', 'false');

      syncCf7Fields(post);

      if (typeof window.CustomEvent === 'function') {
        const event = new window.CustomEvent('wprContactOpen', {
          detail: post,
        });
        document.dispatchEvent(event);
      }
    }

    $(document).on('click', '.wpr-contact-link', function () {
      const $wrapper = $(this).closest('.wpr-rating');
      openModal({
        postId: $wrapper.data('post-id'),
        postTitle: $wrapper.data('post-title') || '',
      });
    });

    $(document).on('click', '[data-wpr-close]', function () {
      closeModal();
    });

    $(document).on('keyup', function (event) {
      if (event.key === 'Escape') {
        closeModal();
      }
    });
  });
})(jQuery);
