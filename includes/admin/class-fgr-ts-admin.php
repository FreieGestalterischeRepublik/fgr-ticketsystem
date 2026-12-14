<?php
defined( 'ABSPATH' ) || exit;

/**
 * Admin-Oberfläche für Agenten: Ticketliste + Ticket-Detailansicht mit
 * Antwortformular. Rein funktional gehalten (bewusst kein eigenes Design,
 * das kommt mit dem Kunden-Frontend später) - nutzt WordPress-Admin-Optik.
 *
 * Hängt sich als Untermenü an das gemeinsame "FGR Plugins"-Menü (siehe
 * fgr-plugin-overview MU-Plugin), wie die anderen FGR-Plugins auch.
 */
class FGR_TS_Admin {

    const PAGE_SLUG     = 'fgr-ticketsystem';
    const NEW_PAGE_SLUG = 'fgr-ticketsystem-new';

    public function __construct() {
        add_action( 'admin_post_fgr_ts_create_for_customer', [ $this, 'handle_create_for_customer' ] );
        add_action( 'admin_menu', [ $this, 'add_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        add_action( 'admin_post_fgr_ts_reply', [ $this, 'handle_reply' ] );
        add_action( 'admin_post_fgr_ts_update', [ $this, 'handle_update' ] );
        add_action( 'admin_post_fgr_ts_bulk', [ $this, 'handle_bulk' ] );
        add_action( 'admin_post_fgr_ts_edit_thread', [ $this, 'handle_edit_thread' ] );
        add_action( 'admin_post_fgr_ts_delete_thread', [ $this, 'handle_delete_thread' ] );
        add_action( 'admin_post_fgr_ts_add_watcher', [ $this, 'handle_add_watcher' ] );
        add_action( 'admin_post_fgr_ts_remove_watcher', [ $this, 'handle_remove_watcher' ] );
        add_action( 'admin_init', [ $this, 'maybe_redirect_customer' ] );
    }

    /**
     * Kunden landen (per "read"-Capability) ebenfalls auf diesem Menüpunkt
     * im wp-admin - statt eines Fehlers bekommen sie einfach ihr eigenes
     * Ticket-Portal im Frontend gezeigt. Muss auf admin_init passieren,
     * NICHT erst im render()-Callback: admin.php hat zu dem Zeitpunkt
     * schon Header/Menü ausgegeben, ein redirect() dort bleibt wirkungslos
     * (leere Seite statt Weiterleitung).
     */
    public function maybe_redirect_customer(): void {
        if ( ( $_GET['page'] ?? '' ) !== self::PAGE_SLUG ) {
            return;
        }
        if ( FGR_TS_Capabilities::is_agent( get_current_user_id() ) ) {
            return;
        }
        wp_safe_redirect( get_permalink( (int) get_option( 'fgr_ts_portal_page_id', 0 ) ) ?: home_url( '/' ) );
        exit;
    }

    public function add_menu(): void {
        // Eigener Menüpunkt auf oberster Ebene (nicht unter "FGR Plugins"),
        // da die Ticketliste ein tägliches Arbeitswerkzeug für Agenten ist,
        // keine gelegentlich aufgerufene Einstellungsseite.
        // Zahl der Tickets, die auf unsere Antwort warten, als Kreis am
        // Menüpunkt - wie bei Kommentaren oder anstehenden Plugin-Updates.
        $menu_title = 'Tickets';
        $waiting    = FGR_TS_Ticket::count_awaiting_reply( get_current_user_id() );
        if ( $waiting > 0 ) {
            $menu_title .= sprintf(
                ' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>',
                $waiting,
                esc_html( sprintf( _n( '%d Ticket wartet auf Antwort', '%d Tickets warten auf Antwort', $waiting ), $waiting ) )
            );
        }

        add_menu_page(
            'Tickets',
            $menu_title,
            'read', // Sichtbarkeit wird im Render selbst per is_agent() geprüft, siehe FGR_MS_Settings als Vorbild
            self::PAGE_SLUG,
            [ $this, 'render' ],
            'dashicons-tickets-alt',
            26
        );

        if ( FGR_TS_Capabilities::is_agent( get_current_user_id() ) ) {
            // Erster Unterpunkt ausdrücklich ohne Zahl, sonst übernimmt
            // WordPress den Menütitel samt Kreis auch für den Unterpunkt.
            add_submenu_page( self::PAGE_SLUG, 'Tickets', 'Tickets', 'read', self::PAGE_SLUG, [ $this, 'render' ] );
            add_submenu_page( self::PAGE_SLUG, 'Neues Ticket', 'Neues Ticket', 'read', self::NEW_PAGE_SLUG, [ $this, 'render_new' ] );
        }
    }

    public function enqueue( string $hook ): void {
        if ( strpos( $hook, self::PAGE_SLUG ) === false ) {
            return;
        }
        wp_enqueue_style( 'fgr-ts-admin', FGR_TS_URL . 'assets/css/admin.css', [], FGR_TS_VERSION );
        wp_enqueue_script( 'fgr-ts-forms', FGR_TS_URL . 'assets/js/forms.js', [], FGR_TS_VERSION, true );
    }

    /**
     * Kunden landen (per "read"-Capability) ebenfalls auf diesem Menüpunkt
     * im wp-admin - statt eines Fehlers bekommen sie einfach ihr eigenes
     * Ticket-Portal im Frontend gezeigt.
     */
    private function require_agent(): int {
        $user_id = get_current_user_id();
        if ( ! FGR_TS_Capabilities::is_agent( $user_id ) ) {
            wp_safe_redirect( get_permalink( (int) get_option( 'fgr_ts_portal_page_id', 0 ) ) ?: home_url( '/' ) );
            exit;
        }
        return $user_id;
    }

    public function render(): void {
        $user_id = $this->require_agent();

        $ticket_id = isset( $_GET['ticket'] ) ? (int) $_GET['ticket'] : 0;
        if ( $ticket_id ) {
            $this->render_detail( $user_id, $ticket_id );
        } else {
            $this->render_list( $user_id );
        }
    }

    // ---------------------------------------------------------------------

    private function render_list( int $user_id ): void {
        global $wpdb;

        $filters = [];
        if ( ! empty( $_GET['status'] ) ) {
            $filters['status_id'] = (int) $_GET['status'];
        }
        $current_orderby = in_array( $_GET['orderby'] ?? '', [ 'customer', 'agent' ], true ) ? $_GET['orderby'] : '';
        $current_order   = 'asc' === strtolower( $_GET['order'] ?? '' ) ? 'asc' : 'desc';
        if ( $current_orderby ) {
            $filters['orderby'] = $current_orderby;
            $filters['order']   = $current_order;
        }
        $search = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
        if ( '' !== $search ) {
            $filters['search'] = $search;
        }

        $tickets   = FGR_TS_Ticket::get_for_user( $user_id, $filters );
        $statuses  = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'statuses' ) . ' ORDER BY sort_order', ARRAY_A );
        $priorities = $this->index_by_id( $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'priorities' ), ARRAY_A ) );
        $categories = $this->index_by_id( $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'categories' ), ARRAY_A ) );
        $status_by_id = $this->index_by_id( $statuses );
        $is_admin_tier = FGR_TS_Capabilities::is_admin_tier( $user_id );
        ?>
        <div class="wrap fgr-ts">
            <h1 class="wp-heading-inline">Tickets</h1>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::NEW_PAGE_SLUG ) ); ?>" class="page-title-action">Neues Ticket</a>
            <hr class="wp-header-end">

            <?php if ( isset( $_GET['bulk_done'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p><?php echo (int) $_GET['bulk_done']; ?> Ticket(s) aktualisiert.</p></div>
            <?php endif; ?>

            <ul class="subsubsub fgr-ts-filters">
                <li><a href="<?php echo esc_url( $this->list_url( [ 's' => $search ] ) ); ?>" class="<?php echo empty( $_GET['status'] ) ? 'current' : ''; ?>">Alle</a></li>
                <?php foreach ( $statuses as $s ) : ?>
                    | <li><a href="<?php echo esc_url( $this->list_url( [ 'status' => (int) $s['id'], 's' => $search ] ) ); ?>"
                        class="<?php echo ( isset( $_GET['status'] ) && (int) $_GET['status'] === (int) $s['id'] ) ? 'current' : ''; ?>"><?php echo esc_html( $s['name'] ); ?></a></li>
                <?php endforeach; ?>
            </ul>

            <form method="get" class="search-box fgr-ts-search" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>">
                <?php if ( ! empty( $_GET['status'] ) ) : ?>
                    <input type="hidden" name="status" value="<?php echo (int) $_GET['status']; ?>">
                <?php endif; ?>
                <label class="screen-reader-text" for="fgr-ts-search-input">Tickets durchsuchen</label>
                <input type="search" id="fgr-ts-search-input" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Nummer, Betreff, Kunde, Text …">
                <button type="submit" class="button">Tickets durchsuchen</button>
            </form>

            <?php if ( '' !== $search ) : ?>
                <p class="fgr-ts-search-info">
                    <?php echo count( $tickets ); ?> Ticket(s) für „<strong><?php echo esc_html( $search ); ?></strong>“
                    <?php echo ! empty( $_GET['status'] ) ? ' mit dem gewählten Status' : ''; ?>
                    · <a href="<?php echo esc_url( $this->list_url( [ 'status' => (int) ( $_GET['status'] ?? 0 ) ] ) ); ?>">Suche aufheben</a>
                </p>
            <?php endif; ?>

            <form id="fgr-ts-bulk-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'fgr_ts_bulk', 'fgr_ts_bulk_nonce' ); ?>
                <input type="hidden" name="action" value="fgr_ts_bulk">
                <?php if ( ! empty( $_GET['status'] ) ) : ?>
                    <input type="hidden" name="return_status" value="<?php echo (int) $_GET['status']; ?>">
                <?php endif; ?>
                <?php if ( '' !== $search ) : ?>
                    <input type="hidden" name="return_search" value="<?php echo esc_attr( $search ); ?>">
                <?php endif; ?>

                <div class="tablenav top">
                    <div class="alignleft actions">
                        <select name="bulk_action">
                            <option value="">Sammelaktion</option>
                            <option value="close">Schließen</option>
                            <?php if ( $is_admin_tier ) : ?>
                                <option value="delete">Löschen</option>
                            <?php endif; ?>
                        </select>
                        <button type="submit" class="button">Anwenden</button>
                    </div>
                </div>

                <table class="widefat striped">
                    <thead>
                        <tr>
                            <td class="manage-column column-cb check-column"><input type="checkbox" id="fgr-ts-select-all"></td>
                            <th>#</th><th>Betreff</th>
                            <th><?php echo $this->sortable_column_header( 'Kunde', 'customer', $current_orderby, $current_order ); ?></th>
                            <th>Status</th><th>Priorität</th><th>Kategorie</th>
                            <th><?php echo $this->sortable_column_header( 'Agent', 'agent', $current_orderby, $current_order ); ?></th>
                            <th>Aktualisiert</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if ( ! $tickets ) : ?>
                        <tr><td colspan="9"><?php echo '' !== $search ? 'Keine Tickets zu dieser Suche gefunden.' : 'Keine Tickets gefunden.'; ?></td></tr>
                    <?php endif; ?>
                    <?php foreach ( $tickets as $t ) :
                        $customer    = get_userdata( (int) $t['customer_id'] );
                        $agent_names = array_filter( array_map( function ( $id ) {
                            $u = get_userdata( $id );
                            return $u ? $u->display_name : null;
                        }, FGR_TS_Ticket::get_agents( (int) $t['id'] ) ) );
                        $status      = $status_by_id[ $t['status_id'] ] ?? null;
                        ?>
                        <tr>
                            <th class="check-column"><input type="checkbox" class="fgr-ts-row-checkbox" name="ticket_ids[]" value="<?php echo (int) $t['id']; ?>"></th>
                            <td><?php echo (int) $t['id']; ?></td>
                            <td><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $t['id'] ) ); ?>"><?php echo esc_html( $t['subject'] ); ?></a></td>
                            <td><?php echo esc_html( $customer ? $customer->display_name : '–' ); ?></td>
                            <td><?php echo $this->badge( $status['name'] ?? '–', $status['color'] ?? '', $status['bg_color'] ?? '' ); ?></td>
                            <td><?php echo esc_html( $priorities[ $t['priority_id'] ]['name'] ?? '–' ); ?></td>
                            <td><?php echo esc_html( $categories[ $t['category_id'] ]['name'] ?? '–' ); ?></td>
                            <td><?php echo esc_html( $agent_names ? implode( ', ', $agent_names ) : '– nicht zugewiesen –' ); ?></td>
                            <td><?php echo esc_html( $this->format_date( $t['date_updated'] ) ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </form>
        </div>
        <script>
        (function() {
            var selectAll = document.getElementById( 'fgr-ts-select-all' );
            if ( selectAll ) {
                selectAll.addEventListener( 'change', function() {
                    document.querySelectorAll( '.fgr-ts-row-checkbox' ).forEach( function( cb ) {
                        cb.checked = selectAll.checked;
                    } );
                } );
            }
            var bulkForm = document.getElementById( 'fgr-ts-bulk-form' );
            if ( bulkForm ) {
                bulkForm.addEventListener( 'submit', function( e ) {
                    var action = bulkForm.querySelector( '[name="bulk_action"]' ).value;
                    var checked = bulkForm.querySelectorAll( '.fgr-ts-row-checkbox:checked' ).length;
                    if ( ! action || ! checked ) {
                        e.preventDefault();
                        return;
                    }
                    if ( 'delete' === action && ! confirm( checked + ' Ticket(s) wirklich endgültig löschen? Das kann nicht rückgängig gemacht werden.' ) ) {
                        e.preventDefault();
                    }
                } );
            }
        })();
        </script>
        <?php
    }

    // ---------------------------------------------------------------------

    private function render_detail( int $user_id, int $ticket_id ): void {
        global $wpdb;

        $ticket = FGR_TS_Ticket::get( $ticket_id );
        if ( ! $ticket || ! FGR_TS_Capabilities::can_view_ticket( $user_id, $ticket ) ) {
            wp_die( 'Ticket nicht gefunden oder keine Berechtigung.' );
        }

        $customer   = get_userdata( (int) $ticket['customer_id'] );
        $threads    = FGR_TS_Ticket::get_threads( $ticket_id );
        $statuses   = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'statuses' ) . ' ORDER BY sort_order', ARRAY_A );
        $priorities = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'priorities' ) . ' ORDER BY sort_order', ARRAY_A );
        $categories = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'categories' ) . ' ORDER BY sort_order', ARRAY_A );
        $agents     = get_users( [ 'meta_key' => 'fgr_ts_is_agent', 'meta_value' => 1 ] );
        $attachments = $this->attachments_by_thread( $ticket_id );
        $is_admin_tier = FGR_TS_Capabilities::is_admin_tier( $user_id );
        // Die erste Nachricht ist die Ticketbeschreibung – nicht einzeln löschbar (dafür Ticket löschen).
        $first_message_id = 0;
        foreach ( $threads as $th ) {
            if ( 'message' === $th['type'] ) {
                $first_message_id = (int) $th['id'];
                break;
            }
        }
        ?>
        <div class="wrap fgr-ts">
            <p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>">&larr; Zurück zur Übersicht</a></p>
            <h1>#<?php echo (int) $ticket['id']; ?> – <?php echo esc_html( $ticket['subject'] ); ?></h1>
            <p class="description">Kunde: <strong><?php echo esc_html( $customer ? $customer->display_name : '–' ); ?></strong>
                (<?php echo esc_html( $customer ? $customer->user_email : '–' ); ?>)</p>

            <div class="fgr-ts-meta-bar">
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-meta-form">
                <?php wp_nonce_field( 'fgr_ts_update_' . $ticket_id, 'fgr_ts_nonce' ); ?>
                <input type="hidden" name="action" value="fgr_ts_update">
                <input type="hidden" name="ticket_id" value="<?php echo (int) $ticket_id; ?>">

                <label>Status
                    <select name="status_id">
                        <?php foreach ( $statuses as $s ) : ?>
                            <option value="<?php echo (int) $s['id']; ?>" <?php selected( $ticket['status_id'], $s['id'] ); ?>><?php echo esc_html( $s['name'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label>Priorität
                    <select name="priority_id">
                        <?php foreach ( $priorities as $p ) : ?>
                            <option value="<?php echo (int) $p['id']; ?>" <?php selected( $ticket['priority_id'], $p['id'] ); ?>><?php echo esc_html( $p['name'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <label>Kategorie
                    <select name="category_id">
                        <?php foreach ( $categories as $c ) : ?>
                            <option value="<?php echo (int) $c['id']; ?>" <?php selected( $ticket['category_id'], $c['id'] ); ?>><?php echo esc_html( $c['name'] ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <?php if ( $is_admin_tier ) :
                    $current_agent_ids = FGR_TS_Ticket::get_agents( $ticket_id );
                    $summary_label     = $current_agent_ids
                        ? sprintf( '%d Agent(en) ausgewählt', count( $current_agent_ids ) )
                        : 'Keiner ausgewählt';
                    ?>
                <label>Agent(en)
                    <details class="fgr-ts-agent-picker">
                        <summary><?php echo esc_html( $summary_label ); ?></summary>
                        <div class="fgr-ts-agent-list">
                            <?php foreach ( $agents as $a ) : ?>
                                <label class="fgr-ts-agent-option">
                                    <input type="checkbox" name="assigned_agents[]" value="<?php echo (int) $a->ID; ?>" <?php checked( in_array( $a->ID, $current_agent_ids, true ) ); ?>>
                                    <?php echo esc_html( $a->display_name ); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </label>
                <?php endif; ?>

                <button type="submit" class="button">Übernehmen</button>
            </form>

            <?php if ( $is_admin_tier ) :
                $watcher_ids   = FGR_TS_Ticket::get_watchers( $ticket_id );
                $summary_label = $watcher_ids ? count( $watcher_ids ) . ' ausgewählt' : 'Keiner ausgewählt';
                // Nur Kunden-Accounts zur Auswahl anbieten (keine Agenten -
                // die haben ohnehin schon Zugriff auf alles/ihre Tickets),
                // und keine, die schon Ersteller oder bereits Teilnehmer sind.
                $excluded_ids  = array_merge( [ (int) $ticket['customer_id'] ], $watcher_ids );
                $addable_users = array_filter( get_users( [ 'orderby' => 'display_name', 'order' => 'ASC' ] ), function ( $u ) use ( $excluded_ids ) {
                    return ! FGR_TS_Capabilities::is_agent( $u->ID ) && ! in_array( $u->ID, $excluded_ids, true );
                } );
                ?>
                <label>Weitere Teilnehmer
                    <details class="fgr-ts-agent-picker">
                        <summary><?php echo esc_html( $summary_label ); ?></summary>
                        <div class="fgr-ts-agent-list">
                            <?php if ( $watcher_ids ) : ?>
                                <ul class="fgr-ts-watcher-list">
                                    <?php foreach ( $watcher_ids as $watcher_id ) :
                                        $watcher = get_userdata( $watcher_id );
                                        if ( ! $watcher ) {
                                            continue;
                                        }
                                        ?>
                                        <li>
                                            <?php echo esc_html( $watcher->display_name ); ?>
                                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-watcher-remove-form">
                                                <?php wp_nonce_field( 'fgr_ts_remove_watcher_' . $ticket_id, 'fgr_ts_nonce' ); ?>
                                                <input type="hidden" name="action" value="fgr_ts_remove_watcher">
                                                <input type="hidden" name="ticket_id" value="<?php echo (int) $ticket_id; ?>">
                                                <input type="hidden" name="watcher_id" value="<?php echo (int) $watcher_id; ?>">
                                                <button type="submit" class="button-link fgr-ts-watcher-remove">entfernen</button>
                                            </form>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php else : ?>
                                <span class="description">Keine</span>
                            <?php endif; ?>

                            <?php if ( ! empty( $_GET['watcher_error'] ) ) : ?>
                                <p class="fgr-ts-watcher-error"><?php echo esc_html( wp_unslash( $_GET['watcher_error'] ) ); ?></p>
                            <?php endif; ?>

                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-watcher-add-form">
                                <?php wp_nonce_field( 'fgr_ts_add_watcher_' . $ticket_id, 'fgr_ts_nonce' ); ?>
                                <input type="hidden" name="action" value="fgr_ts_add_watcher">
                                <input type="hidden" name="ticket_id" value="<?php echo (int) $ticket_id; ?>">
                                <select name="watcher_id">
                                    <option value="">— Benutzer wählen —</option>
                                    <?php foreach ( $addable_users as $u ) : ?>
                                        <option value="<?php echo (int) $u->ID; ?>"><?php echo esc_html( $u->display_name . ' (' . $u->user_email . ')' ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="submit" class="button">Hinzufügen</button>
                            </form>
                        </div>
                    </details>
                </label>
            <?php endif; ?>
            </div>

            <hr>

            <?php if ( ! empty( $_GET['upload_errors'] ) ) : ?>
                <div class="notice notice-error">
                    <?php foreach ( explode( '||', wp_unslash( $_GET['upload_errors'] ) ) as $err ) : ?>
                        <p><?php echo esc_html( $err ); ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ( isset( $_GET['duplicate'] ) ) : ?>
                <div class="notice notice-warning is-dismissible"><p>Das war schon gespeichert (doppelt abgeschickt) und wurde nicht noch einmal angelegt.</p></div>
            <?php endif; ?>
            <?php if ( isset( $_GET['thread_deleted'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>Nachricht gelöscht. Eine bereits verschickte Benachrichtigung lässt sich nicht zurückholen.</p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['opened'] ) && $customer ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p>
                        Ticket eröffnet, die Benachrichtigung ging an <?php echo esc_html( $customer->user_email ); ?>.
                        <?php if ( 'new' === $_GET['opened'] ) : ?>Das Konto wurde neu angelegt, die Mail enthält den Link zum Passwort-Festlegen.<?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-reply-form" enctype="multipart/form-data" data-fgr-ts-once>
                <?php wp_nonce_field( 'fgr_ts_reply_' . $ticket_id, 'fgr_ts_nonce' ); ?>
                <input type="hidden" name="action" value="fgr_ts_reply">
                <input type="hidden" name="ticket_id" value="<?php echo (int) $ticket_id; ?>">
                <h2>Antworten</h2>
                <?php echo $this->wysiwyg_field( '', 160 ); ?>
                <p>
                    <label><input type="checkbox" name="is_note" value="1"> Interne Notiz (für den Kunden nicht sichtbar)</label>
                </p>
                <p>
                    <label for="fgr-ts-attachments">Anhänge (max. 20 MB pro Datei)</label><br>
                    <input type="file" id="fgr-ts-attachments" name="attachments[]" multiple>
                </p>
                <button type="submit" class="button button-primary">Senden</button>
            </form>

            <hr>

            <!-- Wie bei SupportCandy gewohnt: neueste Nachricht oben, älteste unten. -->
            <div class="fgr-ts-thread">
                <?php foreach ( array_reverse( $threads ) as $th ) :
                    $author = $th['author_id'] ? get_userdata( (int) $th['author_id'] ) : null;

                    if ( 'log' === $th['type'] ) : ?>
                        <div class="fgr-ts-log-entry">
                            <?php echo esc_html( $th['body'] ); ?>
                            &ndash; <?php echo esc_html( $author ? $author->display_name : 'System' ); ?>,
                            <?php echo esc_html( $this->format_date( $th['date_created'] ) ); ?>
                        </div>
                        <?php continue; ?>
                    <?php endif;

                    $css_role = 'note' === $th['type'] ? 'note' : $th['author_role'];
                    ?>
                    <div class="fgr-ts-message fgr-ts-message--<?php echo esc_attr( $css_role ); ?>">
                        <div class="fgr-ts-message-meta">
                            <strong><?php echo esc_html( $author ? $author->display_name : 'System' ); ?></strong>
                            <?php if ( 'note' === $th['type'] ) : ?><span class="fgr-ts-note-label">Interne Notiz</span><?php endif; ?>
                            <span class="fgr-ts-message-date"><?php echo esc_html( $this->format_date( $th['date_created'] ) ); ?></span>
                        </div>
                        <div class="fgr-ts-message-body"><?php echo FGR_TS_Ticket::format_body( $th['body'] ); ?></div>
                        <?php if ( ! empty( $attachments[ $th['id'] ] ) ) : ?>
                            <ul class="fgr-ts-attachments">
                                <?php foreach ( $attachments[ $th['id'] ] as $att ) : ?>
                                    <li><a href="<?php echo esc_url( FGR_TS_Attachment::download_url( $att ) ); ?>" target="_blank"><?php echo esc_html( $att['file_name'] ); ?></a></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                        <?php if ( $is_admin_tier ) : ?>
                            <details class="fgr-ts-edit-toggle">
                                <summary>Bearbeiten</summary>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-edit-form" enctype="multipart/form-data" data-fgr-ts-once>
                                    <?php wp_nonce_field( 'fgr_ts_edit_thread_' . $th['id'], 'fgr_ts_nonce' ); ?>
                                    <input type="hidden" name="action" value="fgr_ts_edit_thread">
                                    <input type="hidden" name="thread_id" value="<?php echo (int) $th['id']; ?>">
                                    <?php echo $this->wysiwyg_field( $th['body'], 90 ); ?>
                                    <div class="fgr-ts-edit-attachments">
                                        <?php if ( ! empty( $attachments[ $th['id'] ] ) ) : ?>
                                            <p class="fgr-ts-edit-attachments-title">Vorhandene Anhänge – zum Entfernen anhaken:</p>
                                            <ul>
                                                <?php foreach ( $attachments[ $th['id'] ] as $att ) : ?>
                                                    <li><label><input type="checkbox" name="remove_attachments[]" value="<?php echo (int) $att['id']; ?>"> <?php echo esc_html( $att['file_name'] ); ?></label></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>
                                        <label>Anhänge hinzufügen (max. 20 MB pro Datei)<br>
                                            <input type="file" name="attachments[]" multiple>
                                        </label>
                                    </div>
                                    <button type="submit" class="button">Speichern</button>
                                </form>
                            </details>
                            <?php if ( (int) $th['id'] !== $first_message_id ) : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-delete-thread-form"
                                    onsubmit="return confirm( <?php echo esc_attr( wp_json_encode( ( 'note' === $th['type'] ? 'Diese interne Notiz' : 'Diese Nachricht' ) . ' samt Anhängen endgültig löschen?' ) ); ?> );">
                                    <?php wp_nonce_field( 'fgr_ts_delete_thread_' . $th['id'], 'fgr_ts_nonce' ); ?>
                                    <input type="hidden" name="action" value="fgr_ts_delete_thread">
                                    <input type="hidden" name="thread_id" value="<?php echo (int) $th['id']; ?>">
                                    <button type="submit" class="button-link button-link-delete">Löschen</button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        $this->wysiwyg_script();
    }

    private function wysiwyg_script(): void {
        ?>
        <script>
        (function() {
            // Alle Browser gleich: jede Zeile ein <div> (der Server macht daraus <br>).
            try { document.execCommand( 'defaultParagraphSeparator', false, 'div' ); } catch ( e ) {}

            document.querySelectorAll( '.fgr-ts-wysiwyg' ).forEach( function( wrap ) {
                var editor = wrap.querySelector( '.fgr-ts-wysiwyg-editor' );
                var hidden = wrap.querySelector( '.fgr-ts-wysiwyg-hidden' );
                if ( ! editor || ! hidden ) {
                    return;
                }

                hidden.value = editor.innerHTML;
                editor.addEventListener( 'input', function() {
                    hidden.value = editor.innerHTML;
                } );

                wrap.querySelectorAll( '.fgr-ts-wysiwyg-toolbar button[data-cmd]' ).forEach( function( btn ) {
                    btn.addEventListener( 'click', function() {
                        editor.focus();
                        document.execCommand( btn.getAttribute( 'data-cmd' ), false, null );
                        hidden.value = editor.innerHTML;
                    } );
                } );

                var form = wrap.closest( 'form' );
                if ( form ) {
                    form.addEventListener( 'submit', function() {
                        hidden.value = editor.innerHTML;
                    } );
                }
            } );
        })();
        </script>
        <?php
    }

    // ---------------------------------------------------------------------

    /** Formular: Ein Agent eröffnet ein Ticket für einen Kunden (siehe handle_create_for_customer()). */
    public function render_new(): void {
        global $wpdb;

        $user_id = $this->require_agent();

        // Nach einem Fehler kommen die Eingaben von dort zurück, statt verloren zu gehen.
        $draft = get_transient( $this->draft_key( $user_id ) ) ?: [];
        delete_transient( $this->draft_key( $user_id ) );
        $draft = wp_parse_args( $draft, [ 'error' => '', 'email' => '', 'name' => '', 'subject' => '', 'body' => '', 'category_id' => 0, 'priority_id' => 0 ] );

        $categories = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'categories' ) . ' ORDER BY sort_order', ARRAY_A );
        $priorities = $wpdb->get_results( 'SELECT * FROM ' . FGR_TS_Ticket::table( 'priorities' ) . ' ORDER BY sort_order', ARRAY_A );

        $customers = array_filter( get_users( [ 'orderby' => 'display_name', 'order' => 'ASC' ] ), function ( $u ) {
            return ! FGR_TS_Capabilities::is_agent( (int) $u->ID ) && ! FGR_TS_Registration::is_pending( (int) $u->ID );
        } );
        ?>
        <div class="wrap fgr-ts">
            <h1>Neues Ticket für einen Kunden</h1>
            <p>Der Kunde bekommt deinen Text per E-Mail und kann im Portal oder per Mail antworten. Das Ticket wird dir zugewiesen.</p>

            <?php if ( '' !== $draft['error'] ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( $draft['error'] ); ?></p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="fgr-ts-reply-form" enctype="multipart/form-data" data-fgr-ts-once>
                <?php wp_nonce_field( 'fgr_ts_create_for_customer', 'fgr_ts_nonce' ); ?>
                <input type="hidden" name="action" value="fgr_ts_create_for_customer">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="fgr-ts-new-email">E-Mail des Kunden</label></th>
                        <td>
                            <input type="email" id="fgr-ts-new-email" name="email" class="regular-text" list="fgr-ts-new-customers" autocomplete="off" required value="<?php echo esc_attr( $draft['email'] ); ?>">
                            <datalist id="fgr-ts-new-customers">
                                <?php foreach ( $customers as $customer ) : ?>
                                    <option value="<?php echo esc_attr( strtolower( $customer->user_email ) ); ?>"><?php echo esc_html( $customer->display_name ); ?></option>
                                <?php endforeach; ?>
                            </datalist>
                            <p class="description" id="fgr-ts-new-hint">Bestehende Kunden werden beim Tippen vorgeschlagen. Für eine unbekannte Adresse wird ein Konto angelegt.</p>
                        </td>
                    </tr>
                    <tr id="fgr-ts-new-name-row">
                        <th scope="row"><label for="fgr-ts-new-name">Name (nur bei neuem Konto)</label></th>
                        <td><input type="text" id="fgr-ts-new-name" name="name" class="regular-text" value="<?php echo esc_attr( $draft['name'] ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="fgr-ts-new-subject">Betreff</label></th>
                        <td><input type="text" id="fgr-ts-new-subject" name="subject" class="large-text" maxlength="255" required value="<?php echo esc_attr( $draft['subject'] ); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="fgr-ts-new-category">Kategorie</label></th>
                        <td>
                            <select id="fgr-ts-new-category" name="category_id">
                                <?php foreach ( $categories as $category ) : ?>
                                    <option value="<?php echo (int) $category['id']; ?>" <?php selected( (int) $draft['category_id'], (int) $category['id'] ); ?>><?php echo esc_html( $category['name'] ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="fgr-ts-new-priority">Priorität</label></th>
                        <td>
                            <select id="fgr-ts-new-priority" name="priority_id">
                                <?php foreach ( $priorities as $priority ) : ?>
                                    <option value="<?php echo (int) $priority['id']; ?>" <?php selected( (int) $draft['priority_id'], (int) $priority['id'] ); ?>><?php echo esc_html( $priority['name'] ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                </table>

                <h2>Nachricht an den Kunden</h2>
                <?php echo $this->wysiwyg_field( $draft['body'], 160 ); ?>
                <p>
                    <label for="fgr-ts-attachments">Anhänge (max. 20 MB pro Datei)</label><br>
                    <input type="file" id="fgr-ts-attachments" name="attachments[]" multiple>
                </p>
                <button type="submit" class="button button-primary">Ticket eröffnen und Kunden benachrichtigen</button>
            </form>
        </div>
        <script>
        (function() {
            var email = document.getElementById( 'fgr-ts-new-email' );
            var row   = document.getElementById( 'fgr-ts-new-name-row' );
            var hint  = document.getElementById( 'fgr-ts-new-hint' );
            var known = Array.prototype.map.call( document.querySelectorAll( '#fgr-ts-new-customers option' ), function( option ) {
                return option.value;
            } );

            function update() {
                var value  = email.value.trim().toLowerCase();
                var exists = known.indexOf( value ) !== -1;
                row.style.display = exists ? 'none' : '';
                if ( value ) {
                    hint.textContent = exists ? 'Bestehender Kunde.' : 'Neuer Kunde: Es wird ein Konto mit dieser Adresse angelegt. Bitte auf Tippfehler prüfen.';
                }
            }
            email.addEventListener( 'input', update );
            update();
        })();
        </script>
        <?php
        $this->wysiwyg_script();
    }

    public function handle_create_for_customer(): void {
        global $wpdb;

        $user_id = $this->require_agent();
        check_admin_referer( 'fgr_ts_create_for_customer', 'fgr_ts_nonce' );

        $input = [
            'email'       => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
            'name'        => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
            'subject'     => sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ),
            'body'        => $this->sanitize_rich_body( wp_unslash( $_POST['body'] ?? '' ) ),
            'category_id' => (int) ( $_POST['category_id'] ?? 0 ),
            'priority_id' => (int) ( $_POST['priority_id'] ?? 0 ),
        ];

        $fail = function ( string $error ) use ( $input, $user_id ): void {
            set_transient( $this->draft_key( $user_id ), $input + [ 'error' => $error ], 10 * MINUTE_IN_SECONDS );
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::NEW_PAGE_SLUG ) );
            exit;
        };

        $category_exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . FGR_TS_Ticket::table( 'categories' ) . ' WHERE id = %d', $input['category_id'] ) );
        if ( ! is_email( $input['email'] ) ) {
            $fail( 'Bitte eine gültige E-Mail-Adresse angeben.' );
        }
        if ( '' === $input['subject'] || '' === trim( wp_strip_all_tags( $input['body'] ) ) || ! $category_exists ) {
            $fail( 'Bitte Betreff, Nachricht und Kategorie angeben.' );
        }

        $customer = get_user_by( 'email', $input['email'] );
        if ( $customer && FGR_TS_Capabilities::is_agent( (int) $customer->ID ) ) {
            $fail( 'Diese Adresse gehört einem Agenten, nicht einem Kunden.' );
        }
        // Nicht einfach freischalten: Wer sich mit fremder Adresse registriert, kennt das
        // Passwort dieses Kontos und könnte das Ticket sonst mitlesen.
        if ( $customer && FGR_TS_Registration::is_pending( (int) $customer->ID ) ) {
            $fail( 'Dieses Konto ist noch nicht per E-Mail bestätigt. Bitte warten, bis der Kunde bestätigt hat oder das Konto nach 30 Minuten verfallen ist.' );
        }
        if ( ! $customer && '' === $input['name'] ) {
            $fail( 'Für diese Adresse gibt es noch kein Konto. Bitte auch den Namen angeben.' );
        }

        $is_new_account = ! $customer;
        if ( $is_new_account ) {
            $customer_id = FGR_TS_Registration::create_customer_account( $input['name'], $input['email'] );
            if ( is_wp_error( $customer_id ) ) {
                $fail( 'Konto konnte nicht angelegt werden: ' . $customer_id->get_error_message() );
            }
        } else {
            $customer_id = (int) $customer->ID;
        }

        // Doppelt abgeschickt: zum schon eröffneten Ticket statt ein zweites (und eine zweite Mail).
        $existing = $is_new_account ? 0 : FGR_TS_Ticket::find_recent_duplicate_ticket( (int) $customer_id, $input['subject'] );
        if ( $existing ) {
            wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $existing . '&duplicate=1' ) );
            exit;
        }

        $ip        = $_SERVER['REMOTE_ADDR'] ?? null;
        $ticket_id = FGR_TS_Ticket::create_for_customer( $user_id, (int) $customer_id, $input['subject'], $input['body'], $input['category_id'], $input['priority_id'], $ip, $is_new_account );
        if ( ! $ticket_id ) {
            if ( $is_new_account ) {
                wp_delete_user( (int) $customer_id );
            }
            $fail( 'Ticket konnte nicht angelegt werden.' );
        }

        $errors = [];
        if ( ! empty( $_FILES['attachments'] ) ) {
            $thread_id = (int) ( FGR_TS_Ticket::get_threads( $ticket_id )[0]['id'] ?? 0 );
            $errors    = FGR_TS_Attachment::handle_uploads( $_FILES['attachments'], $ticket_id, $thread_id, $user_id );
        }

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket_id . '&opened=' . ( $is_new_account ? 'new' : 'existing' ) );
        if ( $errors ) {
            $redirect = add_query_arg( 'upload_errors', rawurlencode( implode( '||', $errors ) ), $redirect );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    private function draft_key( int $user_id ): string {
        return 'fgr_ts_new_ticket_draft_' . $user_id;
    }

    public function handle_reply(): void {
        $user_id   = $this->require_agent();
        $ticket_id = (int) ( $_POST['ticket_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_reply_' . $ticket_id, 'fgr_ts_nonce' );

        $ticket = FGR_TS_Ticket::get( $ticket_id );
        if ( ! $ticket || ! FGR_TS_Capabilities::can_reply_ticket( $user_id, $ticket ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        $body    = $this->sanitize_rich_body( wp_unslash( $_POST['body'] ?? '' ) );
        $is_note = ! empty( $_POST['is_note'] );
        $errors  = [];

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket_id );
        // Doppelt abgeschickt (Doppelklick, langsame Verbindung): nicht noch einmal anlegen und benachrichtigen.
        if ( $body !== '' && FGR_TS_Ticket::find_recent_duplicate( $ticket_id, $is_note ? 'note' : 'message', $user_id, $body ) ) {
            wp_safe_redirect( add_query_arg( 'duplicate', 1, $redirect ) );
            exit;
        }

        if ( $body !== '' ) {
            $thread_id = FGR_TS_Ticket::add_thread( $ticket_id, $is_note ? 'note' : 'message', $user_id, 'agent', $body, $_SERVER['REMOTE_ADDR'] ?? null );

            if ( ! empty( $_FILES['attachments'] ) ) {
                $errors = FGR_TS_Attachment::handle_uploads( $_FILES['attachments'], $ticket_id, $thread_id, $user_id );
            }
        }

        if ( $errors ) {
            $redirect = add_query_arg( 'upload_errors', rawurlencode( implode( '||', $errors ) ), $redirect );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_update(): void {
        $user_id   = $this->require_agent();
        $ticket_id = (int) ( $_POST['ticket_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_update_' . $ticket_id, 'fgr_ts_nonce' );

        $ticket = FGR_TS_Ticket::get( $ticket_id );
        if ( ! $ticket || ! FGR_TS_Capabilities::can_view_ticket( $user_id, $ticket ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        global $wpdb;
        $wpdb->update( FGR_TS_Ticket::table( 'tickets' ), [
            'priority_id'  => (int) $_POST['priority_id'],
            'category_id'  => (int) $_POST['category_id'],
            'date_updated' => current_time( 'mysql' ),
        ], [ 'id' => $ticket_id ] );

        if ( (int) $_POST['status_id'] !== (int) $ticket['status_id'] ) {
            FGR_TS_Ticket::set_status( $ticket_id, (int) $_POST['status_id'], $user_id );
        }

        if ( FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            $new_agents = array_map( 'intval', (array) ( $_POST['assigned_agents'] ?? [] ) );
            FGR_TS_Ticket::set_agents( $ticket_id, $new_agents, $user_id );
        }

        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket_id ) );
        exit;
    }

    /**
     * Weiteren bestehenden Benutzer zum Ticket hinzufügen (z.B. ein
     * weiterer Ansprechpartner derselben Firma) - nur Admin-Tier. Auswahl
     * per Dropdown (siehe render_detail()) statt Freitext, da es nur
     * bestehende Accounts sein können (Konto muss vorher angelegt sein).
     */
    public function handle_add_watcher(): void {
        $user_id   = $this->require_agent();
        $ticket_id = (int) ( $_POST['ticket_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_add_watcher_' . $ticket_id, 'fgr_ts_nonce' );

        if ( ! FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        $ticket = FGR_TS_Ticket::get( $ticket_id );
        if ( ! $ticket ) {
            wp_die( 'Ticket nicht gefunden.' );
        }

        $watcher_id = (int) ( $_POST['watcher_id'] ?? 0 );
        $new_user   = $watcher_id ? get_userdata( $watcher_id ) : false;
        $error      = '';

        if ( ! $watcher_id ) {
            $error = 'Bitte einen Benutzer auswählen.';
        } elseif ( ! $new_user ) {
            $error = 'Benutzer nicht gefunden.';
        } elseif ( $watcher_id === (int) $ticket['customer_id'] ) {
            $error = 'Dieser Benutzer ist bereits der Ersteller des Tickets.';
        } else {
            FGR_TS_Ticket::add_watcher( $ticket_id, $watcher_id );
        }

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket_id );
        if ( $error ) {
            $redirect = add_query_arg( 'watcher_error', rawurlencode( $error ), $redirect );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    public function handle_remove_watcher(): void {
        $user_id   = $this->require_agent();
        $ticket_id = (int) ( $_POST['ticket_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_remove_watcher_' . $ticket_id, 'fgr_ts_nonce' );

        if ( ! FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        FGR_TS_Ticket::remove_watcher( $ticket_id, (int) ( $_POST['watcher_id'] ?? 0 ) );

        wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket_id ) );
        exit;
    }

    /** Nachträgliches Bearbeiten einer Nachricht/Notiz (Text und Anhänge) - nur Admin-Tier. */
    public function handle_edit_thread(): void {
        $user_id   = $this->require_agent();
        $thread_id = (int) ( $_POST['thread_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_edit_thread_' . $thread_id, 'fgr_ts_nonce' );

        if ( ! FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        $thread = FGR_TS_Ticket::get_thread( $thread_id );
        $ticket = $thread ? FGR_TS_Ticket::get( (int) $thread['ticket_id'] ) : null;
        if ( ! $thread || ! $ticket ) {
            wp_die( 'Nachricht nicht gefunden.' );
        }

        // Text nur speichern (und „bearbeitet“ protokollieren), wenn er sich wirklich geändert hat –
        // sonst stünde bei reinen Anhang-Änderungen fälschlich „Nachricht bearbeitet“ im Verlauf.
        $body = $this->sanitize_rich_body( wp_unslash( $_POST['body'] ?? '' ) );
        if ( '' !== $body && $body !== $thread['body'] && $body !== $this->sanitize_rich_body( $thread['body'] ) ) {
            FGR_TS_Ticket::update_thread_body( $thread_id, $body, $user_id );
        }

        // Anhänge entfernen – nur solche, die wirklich zu dieser Nachricht gehören.
        $removed = [];
        foreach ( array_map( 'intval', (array) ( $_POST['remove_attachments'] ?? [] ) ) as $attachment_id ) {
            $name = FGR_TS_Attachment::delete_one( $attachment_id, $thread_id );
            if ( null !== $name ) {
                $removed[] = $name;
            }
        }

        // Anhänge hinzufügen
        $errors = [];
        $added  = [];
        if ( ! empty( $_FILES['attachments'] ) ) {
            $before = wp_list_pluck( FGR_TS_Attachment::for_thread( $thread_id ), 'file_name', 'id' );
            $errors = FGR_TS_Attachment::handle_uploads( $_FILES['attachments'], (int) $ticket['id'], $thread_id, $user_id );
            $added  = array_values( array_diff_key( wp_list_pluck( FGR_TS_Attachment::for_thread( $thread_id ), 'file_name', 'id' ), $before ) );
        }

        if ( $added ) {
            FGR_TS_Ticket::add_thread( (int) $ticket['id'], 'log', $user_id, 'agent', 'Anhang hinzugefügt: ' . implode( ', ', $added ), null, false );
        }
        if ( $removed ) {
            FGR_TS_Ticket::add_thread( (int) $ticket['id'], 'log', $user_id, 'agent', 'Anhang entfernt: ' . implode( ', ', $removed ), null, false );
        }

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket['id'] );
        if ( $errors ) {
            $redirect = add_query_arg( 'upload_errors', rawurlencode( implode( '||', $errors ) ), $redirect );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * Einzelne Nachricht oder interne Notiz löschen (z. B. doppelt abgeschickt) – nur Admin-Tier.
     * Anhänge der Nachricht werden mitgelöscht, im Verlauf bleibt ein Eintrag stehen.
     */
    public function handle_delete_thread(): void {
        $user_id   = $this->require_agent();
        $thread_id = (int) ( $_POST['thread_id'] ?? 0 );
        check_admin_referer( 'fgr_ts_delete_thread_' . $thread_id, 'fgr_ts_nonce' );

        if ( ! FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            wp_die( 'Keine Berechtigung.' );
        }

        $thread = FGR_TS_Ticket::get_thread( $thread_id );
        $ticket = $thread ? FGR_TS_Ticket::get( (int) $thread['ticket_id'] ) : null;
        if ( ! $thread || ! $ticket ) {
            wp_die( 'Nachricht nicht gefunden.' );
        }

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&ticket=' . $ticket['id'] );
        if ( FGR_TS_Ticket::delete_thread( $thread_id, $user_id ) ) {
            $redirect = add_query_arg( 'thread_deleted', 1, $redirect );
        }
        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * Sammelverarbeitung aus der Übersicht: Schließen (alle Agenten,
     * jeweils nur für Tickets mit Zugriff) oder Löschen (nur Admin-Tier,
     * siehe FGR_TS_Capabilities - Löschen ist eine destruktive Aktion,
     * die normale Agenten nicht auslösen können sollen).
     */
    public function handle_bulk(): void {
        $user_id = $this->require_agent();
        check_admin_referer( 'fgr_ts_bulk', 'fgr_ts_bulk_nonce' );

        $bulk_action = sanitize_key( $_POST['bulk_action'] ?? '' );
        $ticket_ids  = array_map( 'intval', (array) ( $_POST['ticket_ids'] ?? [] ) );
        $count       = 0;

        if ( $ticket_ids && 'close' === $bulk_action ) {
            global $wpdb;
            $closed_status_id = (int) $wpdb->get_var(
                "SELECT id FROM " . FGR_TS_Ticket::table( 'statuses' ) . " WHERE is_closed = 1 ORDER BY sort_order ASC LIMIT 1"
            );
            if ( $closed_status_id ) {
                foreach ( $ticket_ids as $ticket_id ) {
                    $ticket = FGR_TS_Ticket::get( $ticket_id );
                    if ( $ticket && FGR_TS_Capabilities::can_reply_ticket( $user_id, $ticket ) ) {
                        FGR_TS_Ticket::set_status( $ticket_id, $closed_status_id, $user_id );
                        $count++;
                    }
                }
            }
        } elseif ( $ticket_ids && 'delete' === $bulk_action && FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            foreach ( $ticket_ids as $ticket_id ) {
                if ( FGR_TS_Ticket::get( $ticket_id ) ) {
                    FGR_TS_Ticket::delete( $ticket_id );
                    $count++;
                }
            }
        }

        $redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
        if ( ! empty( $_POST['return_status'] ) ) {
            $redirect = add_query_arg( 'status', (int) $_POST['return_status'], $redirect );
        }
        $return_search = trim( sanitize_text_field( wp_unslash( $_POST['return_search'] ?? '' ) ) );
        if ( '' !== $return_search ) {
            $redirect = add_query_arg( 's', rawurlencode( $return_search ), $redirect );
        }
        $redirect = add_query_arg( 'bulk_done', $count, $redirect );
        wp_safe_redirect( $redirect );
        exit;
    }

    // ---------------------------------------------------------------------

    /**
     * Nachrichtentext aus dem WYSIWYG-Feld (siehe wysiwyg_field()) säubern:
     * sanitize_textarea_field() würde ALLE HTML-Tags entfernen (auch die
     * gewünschten Fett/Kursiv/Unterstrichen-Tags) - hier bewusst nur genau
     * diese drei plus Zeilenumbrüche erlauben, alles andere raus.
     */
    private function sanitize_rich_body( string $raw ): string {
        // Der Editor (contenteditable) packt jede neue Zeile in ein <div>
        // (Chrome/Safari) bzw. <p>, eine Leerzeile in <div><br></div>.
        // wp_kses() würde die Blöcke ersatzlos entfernen und die Zeilen
        // aneinanderkleben ("Viele GrüßeMarc") - deshalb vorher in <br>
        // umwandeln: jeder Block = eine Zeile.
        $raw = (string) preg_replace( '#<(div|p)\b[^>]*>\s*<br\s*/?>\s*</\1>#i', "\n", $raw );
        $raw = (string) preg_replace( '#<(div|p)\b[^>]*>#i', "\n", $raw );
        $raw = (string) preg_replace( '#</(div|p)>#i', '', $raw );
        $raw = (string) preg_replace( '#<br\s*/?>#i', "\n", $raw );
        $raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
        $raw = trim( $raw );
        $raw = str_replace( "\n", '<br>', $raw );

        return trim( wp_kses( $raw, [
            'strong' => [],
            'b'      => [],
            'em'     => [],
            'i'      => [],
            'u'      => [],
            'br'     => [],
        ] ) );
    }

    /**
     * Echtes WYSIWYG statt rohem HTML im Textfeld: ein contenteditable-Div
     * mit Fett/Kursiv/Unterstrichen-Buttons (document.execCommand - bewusst
     * kein TinyMCE/voller Editor). Der Inhalt wird per JS laufend in die
     * eigentlich abgeschickte (versteckte) Textarea gespiegelt, damit am
     * Server weiterhin ganz normal $_POST['body'] ankommt.
     *
     * $initial_html: bestehender Inhalt (Bearbeiten) oder leer (Antworten) -
     * schon sicheres HTML (kommt entweder leer oder aus der eigenen DB, die
     * nur über sanitize_rich_body() befüllt wird).
     */
    private function wysiwyg_field( string $initial_html, int $min_height ): string {
        return '<div class="fgr-ts-wysiwyg">'
            . '<div class="fgr-ts-wysiwyg-toolbar">'
            . '<button type="button" data-cmd="bold" title="Fett"><strong>F</strong></button>'
            . '<button type="button" data-cmd="italic" title="Kursiv"><em>K</em></button>'
            . '<button type="button" data-cmd="underline" title="Unterstrichen"><u>U</u></button>'
            . '</div>'
            . '<div class="fgr-ts-wysiwyg-editor" contenteditable="true" style="min-height:' . (int) $min_height . 'px;">' . $initial_html . '</div>'
            . '<textarea name="body" class="fgr-ts-wysiwyg-hidden"></textarea>'
            . '</div>';
    }

    /** Klickbarer Spaltenkopf zum Sortieren (Kunde/Agent) - erster Klick aufsteigend, erneuter Klick dreht um. */
    private function sortable_column_header( string $label, string $column, string $current_orderby, string $current_order ): string {
        $is_active = $current_orderby === $column;
        $next_order = ( $is_active && 'asc' === $current_order ) ? 'desc' : 'asc';

        $args = [ 'orderby' => $column, 'order' => $next_order ];
        if ( ! empty( $_GET['status'] ) ) {
            $args['status'] = (int) $_GET['status'];
        }
        $args['s'] = trim( sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ) );
        $url = $this->list_url( $args );

        $arrow = '';
        if ( $is_active ) {
            $arrow = ' <span aria-hidden="true">' . ( 'asc' === $current_order ? '&#9650;' : '&#9660;' ) . '</span>';
        }

        return sprintf(
            '<a href="%s">%s%s</a>',
            esc_url( $url ),
            esc_html( $label ),
            $arrow
        );
    }

    /** Adresse der Ticketliste; leere Parameter werden weggelassen, Suchbegriff wird kodiert. */
    private function list_url( array $args = [] ): string {
        $args = array_filter( $args, function ( $v ) {
            return '' !== $v && 0 !== $v && null !== $v;
        } );
        if ( isset( $args['s'] ) ) {
            $args['s'] = rawurlencode( (string) $args['s'] );
        }
        return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
    }

    private function index_by_id( array $rows ): array {
        $out = [];
        foreach ( $rows as $row ) {
            $out[ (int) $row['id'] ] = $row;
        }
        return $out;
    }

    private function attachments_by_thread( int $ticket_id ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . FGR_TS_Ticket::table( 'attachments' ) . ' WHERE ticket_id = %d',
            $ticket_id
        ), ARRAY_A );
        $out = [];
        foreach ( $rows as $row ) {
            $out[ (int) $row['thread_id'] ][] = $row;
        }
        return $out;
    }

    private function badge( string $label, string $color, string $bg ): string {
        if ( ! $color && ! $bg ) {
            return esc_html( $label );
        }
        return sprintf(
            '<span class="fgr-ts-badge" style="color:%s;background:%s;">%s</span>',
            esc_attr( $color ), esc_attr( $bg ), esc_html( $label )
        );
    }

    private function format_date( ?string $mysql_date ): string {
        if ( ! $mysql_date ) return '–';
        $ts = strtotime( $mysql_date );
        return $ts ? date_i18n( 'd.m.Y H:i', $ts ) : '–';
    }
}
