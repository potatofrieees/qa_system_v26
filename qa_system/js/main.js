/**
 * S.I.T.A QA System — Global JS
 */

// ── Modal helpers ─────────────────────────────────────────────
function openModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.add('open');
}
function closeModal(id) {
    const el = document.getElementById(id);
    if (el) el.classList.remove('open');
}

// ── Live unread notification badge ───────────────────────────
function refreshNotifBadge() {
    fetch('get_unread_count.php', { credentials: 'same-origin' })
        .then(r => r.ok ? r.json() : null)
        .then(data => {
            if (!data) return;
            document.querySelectorAll('.notif-badge').forEach(el => {
                if (data.count > 0) {
                    el.textContent = data.count;
                    el.style.display = 'flex';
                } else {
                    el.style.display = 'none';
                }
            });
        })
        .catch(() => {}); // Silently ignore fetch errors
}
// Poll every 60 seconds
setInterval(refreshNotifBadge, 60000);

// ── On DOM ready ──────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', () => {

    // Auto-dismiss alerts after 6 seconds
    document.querySelectorAll('.alert').forEach(a => {
        setTimeout(() => {
            a.style.transition = 'opacity .5s';
            a.style.opacity = '0';
            setTimeout(() => a.remove(), 500);
        }, 6000);
    });

    // ESC key closes any open modal
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            document.querySelectorAll('.modal-overlay.open').forEach(m => m.classList.remove('open'));
        }
    });

    // Click overlay background to close modal
    document.querySelectorAll('.modal-overlay').forEach(overlay => {
        overlay.addEventListener('click', e => {
            if (e.target === overlay) overlay.classList.remove('open');
        });
    });

    // Mobile sidebar toggle
    const sidebar   = document.getElementById('sidebar');
    const toggleBtn = document.getElementById('sidebar-toggle');
    if (sidebar && toggleBtn) {
        toggleBtn.addEventListener('click', e => {
            e.stopPropagation();
            sidebar.classList.toggle('open');
        });
    }
    // Close sidebar when clicking outside on mobile
    if (sidebar) {
        document.addEventListener('click', e => {
            if (window.innerWidth < 900 &&
                !sidebar.contains(e.target) &&
                e.target !== toggleBtn) {
                sidebar.classList.remove('open');
            }
        });
    }
});
