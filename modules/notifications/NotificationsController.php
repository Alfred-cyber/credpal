<?php
// ================================================================
// CREDPAL — Notifications Controller
// ================================================================

class NotificationsController
{
    /**
     * GET /notifications
     */
    public function index(array $params): void
    {
        $user = Auth::guard();
        ['page' => $page, 'perPage' => $perPage] = Helper::paginationParams();

        $unreadOnly = Request::query('unread', '') === '1';

        $sql   = 'SELECT * FROM notifications WHERE user_id = ?';
        $binds = [$user['id']];

        if ($unreadOnly) {
            $sql .= ' AND read_at IS NULL';
        }

        $sql .= ' ORDER BY created_at DESC';
        $result = DB::paginate($sql, $binds, $page, $perPage);

        // Include unread count
        $unreadCount = (int) DB::val(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL',
            [$user['id']]
        );

        Response::paginated(array_merge($result, ['unread_count' => $unreadCount]));
    }

    /**
     * PATCH /notifications/{id}/read
     */
    public function markRead(array $params): void
    {
        $user   = Auth::guard();
        $notifId= Helper::routeId($params);

        $notif = DB::row('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$notifId, $user['id']]);
        if (!$notif) Response::notFound('Notification not found');

        DB::run('UPDATE notifications SET read_at = NOW() WHERE id = ?', [$notifId]);
        Response::success(null, 'Marked as read');
    }

    /**
     * POST /notifications/read-all
     */
    public function markAllRead(array $params): void
    {
        $user = Auth::guard();
        DB::run('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL', [$user['id']]);
        Response::success(null, 'All notifications marked as read');
    }

    /**
     * DELETE /notifications/{id}
     */
    public function delete(array $params): void
    {
        $user    = Auth::guard();
        $notifId = Helper::routeId($params);

        $notif = DB::row('SELECT id FROM notifications WHERE id = ? AND user_id = ?', [$notifId, $user['id']]);
        if (!$notif) Response::notFound('Notification not found');

        DB::run('DELETE FROM notifications WHERE id = ?', [$notifId]);
        Response::success(null, 'Notification deleted');
    }
}
