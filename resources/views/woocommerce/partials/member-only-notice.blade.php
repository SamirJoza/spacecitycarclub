{{--
  File path + filename: resources/views/woocommerce/partials/member-only-notice.blade.php

  Purpose:
  - Members-only note shown on the single product page in place of the
    add-to-cart form when a non-member views a member-only product.

  Why:
  - Member-only products are public so visitors can discover them, but only
    members can buy them. This note explains why and offers the next step.

  Data:
  - $notice comes from App\Support\Woo\ProductAccess::memberOnlyNoticeFor().
    Keys: state (guest | lapsed | customer), heading, message, hint, actions[]
    (label, url, primary). Copy and the sign-up page are edited in
    Theme Settings → Shop Settings.

  Notes:
  - Purchase is still blocked on the server (ProductAccess); this partial is
    presentation only.
  - Styles: resources/css/components/woocommerce-member-only.css.
--}}

@php
  $notice = is_array($notice ?? null) ? $notice : [];
  $actions = is_array($notice['actions'] ?? null) ? $notice['actions'] : [];
  $noticeId = 'sccc-member-only-' . wp_unique_id();
@endphp

@if (! empty($notice))
  <div
    class="sccc-surface sccc-surface--panel sccc-surface--accent sccc-member-only-notice"
    data-sccc-member-only="{{ esc_attr($notice['state'] ?? '') }}"
    role="note"
    aria-labelledby="{{ esc_attr($noticeId) }}"
  >
    <div class="sccc-member-only-notice__head">
      <span class="material-symbols-outlined sccc-member-only-notice__icon" aria-hidden="true">lock</span>

      <p id="{{ esc_attr($noticeId) }}" class="sccc-member-only-notice__heading">
        {{ $notice['heading'] ?? '' }}
      </p>
    </div>

    @if (! empty($notice['message']))
      <p class="sccc-member-only-notice__message">
        {{ $notice['message'] }}
      </p>
    @endif

    @if (! empty($notice['hint']))
      <p class="sccc-member-only-notice__hint">
        {{ $notice['hint'] }}
      </p>
    @endif

    @if (! empty($actions))
      <div class="sccc-member-only-notice__actions">
        @foreach ($actions as $action)
          <a
            href="{{ esc_url($action['url'] ?? '') }}"
            class="btn {{ ! empty($action['primary']) ? 'btn-primary' : '' }} sccc-member-only-notice__button"
          >
            {{ $action['label'] ?? '' }}
          </a>
        @endforeach
      </div>
    @endif
  </div>
@endif
