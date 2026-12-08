<div class="dropdown notification-bell" data-notification-bell
    data-feed-url="{{ route('notifications.feed') }}" data-read-all-url="{{ route('notifications.read-all') }}">
    <button class="btn btn-light position-relative" type="button" id="notificationBell"
        data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifikasi" title="Notifikasi">
        <i class="bi bi-bell" aria-hidden="true"></i>
        <span class="notification-count badge rounded-pill bg-danger d-none" data-notification-count aria-hidden="true"></span>
    </button>
    <div class="dropdown-menu dropdown-menu-end notification-menu p-0" aria-labelledby="notificationBell">
        <div class="d-flex justify-content-between align-items-center gap-2 p-3 border-bottom">
            <strong>Notifikasi</strong>
            <button class="btn btn-link btn-sm p-0" type="button" data-notification-read-all disabled>Tandai semua dibaca</button>
        </div>
        <div class="notification-list" data-notification-list></div>
        <div class="small text-secondary p-3" data-notification-status role="status">Memuat notifikasi...</div>
        <div class="p-3 border-top">
            <a class="btn btn-primary btn-sm w-100 d-flex align-items-center justify-content-center gap-2" href="{{ route('notifications.index') }}">
                <span>Lihat semua notifikasi</span>
                <i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    </div>
    <span class="visually-hidden" data-notification-announcement role="status" aria-live="polite"></span>
</div>
