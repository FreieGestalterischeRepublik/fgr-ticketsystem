<?php
defined( 'ABSPATH' ) || exit;

/**
 * Model-Klasse: alle schreibenden/lesenden Zugriffe auf Tickets & Threads
 * laufen hier durch - UI (Admin, Frontend, REST) ruft nur diese Methoden auf.
 *
 * Löst bei wichtigen Ereignissen WP-Actions aus, an die sich
 * FGR_TS_Notifications (E-Mails) und später weitere Dinge (Aktivitäts-Log
 * im UI etc.) anhängen können.
 */
class FGR_TS_Ticket {

    public static function table( string $name ): string {
        global $wpdb;
        return $wpdb->prefix . 'fgr_ts_' . $name;
    }

    /**
     * Legt ein neues Ticket samt erster Nachricht (Beschreibung) an.
     * Gibt die neue Ticket-ID zurück.
     */
    public static function create( int $customer_id, string $subject, string $body, int $category_id, ?string $ip_address = null, ?int $priority_id = null, string $source = 'web', bool $gdpr_consent = true ): int {
        $ticket_id = self::insert_ticket( $customer_id, $subject, $category_id, $ip_address, $priority_id, $source, $gdpr_consent );

        // $trigger_reply_events = false: die erste Nachricht eines Tickets ist
        // die Beschreibung, keine "Antwort" - sonst würde der Status sofort
        // automatisch auf "Warten auf FGR-Antwort" vorrücken und zusätzlich zu
        // "Neues Ticket" noch eine (inhaltslose) "Kunde hat geantwortet"-Mail
        // an alle Agenten gehen (siehe FGR_TS_Notifications::on_ticket_replied()).
        self::add_thread( $ticket_id, 'message', $customer_id, 'customer', $body, $ip_address, false );

        do_action( 'fgr_ts_ticket_created', $ticket_id );

        return $ticket_id;
    }

    /**
     * Ein Agent eröffnet ein Ticket für einen Kunden: Der Agent ist Autor der
     * ersten Nachricht und zugewiesen, der Ball liegt beim Kunden. Darum geht
     * die Mail an den Kunden statt an alle Agenten ("fgr_ts_ticket_created"
     * wird bewusst nicht ausgelöst). Keine Einwilligung abgefragt.
     */
    public static function create_for_customer( int $agent_id, int $customer_id, string $subject, string $body, int $category_id, ?int $priority_id, ?string $ip_address, bool $is_new_account ): int {
        $ticket_id = self::insert_ticket( $customer_id, $subject, $category_id, $ip_address, $priority_id, 'agent', false );
        if ( ! $ticket_id ) {
            return 0;
        }

        self::add_thread( $ticket_id, 'message', $agent_id, 'agent', $body, $ip_address, false );
        self::set_agents( $ticket_id, [ $agent_id ], $agent_id );
        self::set_status_by_name( $ticket_id, 'Warten auf Kundenantwort' );

        do_action( 'fgr_ts_ticket_opened_for_customer', $ticket_id, $agent_id, $is_new_account );

        return $ticket_id;
    }

    private static function insert_ticket( int $customer_id, string $subject, int $category_id, ?string $ip_address, ?int $priority_id, string $source, bool $gdpr_consent ): int {
        global $wpdb;

        $default_status_id = (int) $wpdb->get_var( "SELECT id FROM " . self::table( 'statuses' ) . " WHERE is_closed = 0 ORDER BY sort_order ASC LIMIT 1" );
        if ( ! $priority_id || ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::table( 'priorities' ) . " WHERE id = %d", $priority_id ) ) ) {
            $priority_id = (int) $wpdb->get_var( "SELECT id FROM " . self::table( 'priorities' ) . " ORDER BY sort_order ASC LIMIT 1" );
        }
        $now = current_time( 'mysql' );

        $wpdb->insert( self::table( 'tickets' ), [
            'subject'      => $subject,
            'customer_id'  => $customer_id,
            'status_id'    => $default_status_id,
            'priority_id'  => $priority_id,
            'category_id'  => $category_id,
            'source'       => $source,
            'ip_address'   => $ip_address,
            'gdpr_consent' => $gdpr_consent ? 1 : 0,
            'date_created' => $now,
            'date_updated' => $now,
        ] );
        return (int) $wpdb->insert_id;
    }

    /**
     * Fügt eine Nachricht/Notiz/Log-Zeile zu einem Ticket hinzu und
     * aktualisiert bei "message" automatisch den Status (siehe
     * Planungs-Notizen: Kundenantwort -> "Warten auf FGR-Antwort",
     * Agentenantwort -> "Warten auf Kundenantwort").
     */
    public static function add_thread( int $ticket_id, string $type, ?int $author_id, string $author_role, string $body, ?string $ip_address = null, bool $trigger_reply_events = true ): int {
        global $wpdb;

        $wpdb->insert( self::table( 'threads' ), [
            'ticket_id'    => $ticket_id,
            'type'         => $type,
            'author_id'    => $author_id,
            'author_role'  => $author_role,
            'body'         => $body,
            'ip_address'   => $ip_address,
            'date_created' => current_time( 'mysql' ),
        ] );
        $thread_id = (int) $wpdb->insert_id;

        $wpdb->update( self::table( 'tickets' ), [ 'date_updated' => current_time( 'mysql' ) ], [ 'id' => $ticket_id ] );

        if ( $trigger_reply_events && 'message' === $type && in_array( $author_role, [ 'customer', 'agent' ], true ) ) {
            self::auto_advance_status( $ticket_id, $author_role );
            do_action( 'fgr_ts_ticket_replied', $ticket_id, $author_role, $thread_id );
        }

        return $thread_id;
    }

    /**
     * Status-Automatik wie bisher in SupportCandy: Kundenantwort setzt auf
     * "Warten auf FGR-Antwort", Agentenantwort auf "Warten auf Kundenantwort".
     * Fest verdrahtet über den Status-Namen, nicht über eine ID, damit es
     * robust gegen Reihenfolge-Änderungen in der Stammdaten-Tabelle bleibt.
     */
    private static function auto_advance_status( int $ticket_id, string $author_role ): void {
        $target_name = 'customer' === $author_role ? 'Warten auf FGR-Antwort' : 'Warten auf Kundenantwort';
        self::set_status_by_name( $ticket_id, $target_name );
    }

    public static function set_status_by_name( int $ticket_id, string $status_name, ?int $changed_by = null ): void {
        global $wpdb;
        $status_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM " . self::table( 'statuses' ) . " WHERE name = %s", $status_name ) );
        if ( $status_id ) {
            self::set_status( $ticket_id, $status_id, $changed_by );
        }
    }

    /**
     * $changed_by: nur bei einer BEWUSSTEN Status-Änderung (Dropdown im
     * Admin, Status-Buttons im Frontend) mitgeben - erzeugt dann einen
     * sichtbaren Verlaufseintrag ("Status geändert zu ..."), ähnlich wie
     * bisher bei SupportCandy. Die automatische Status-Umschaltung bei
     * einer Antwort (auto_advance_status()) lässt das bewusst weg, sonst
     * gäbe es bei jeder Antwort einen doppelten/redundanten Eintrag.
     */
    public static function set_status( int $ticket_id, int $status_id, ?int $changed_by = null ): void {
        global $wpdb;
        $status      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table( 'statuses' ) . " WHERE id = %d", $status_id ), ARRAY_A );
        $is_closed   = $status ? (int) $status['is_closed'] : 0;

        $data = [ 'status_id' => $status_id, 'date_updated' => current_time( 'mysql' ) ];
        $data['date_closed'] = $is_closed ? current_time( 'mysql' ) : null;

        $wpdb->update( self::table( 'tickets' ), $data, [ 'id' => $ticket_id ] );

        if ( $changed_by && $status ) {
            $role = FGR_TS_Capabilities::is_agent( $changed_by ) ? 'agent' : 'customer';
            self::add_thread( $ticket_id, 'log', $changed_by, $role, sprintf( 'Status geändert zu "%s"', $status['name'] ) );
        }

        do_action( 'fgr_ts_ticket_status_changed', $ticket_id, $status_id, (bool) $is_closed );
    }

    /** Liste der zugewiesenen Agenten (wp_users.ID) eines Tickets. */
    public static function get_agents( int $ticket_id ): array {
        global $wpdb;
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT agent_id FROM " . self::table( 'ticket_agents' ) . " WHERE ticket_id = %d", $ticket_id
        ) ) );
    }

    /**
     * Setzt die komplette Zuweisung (ersetzt die bisherige Liste - ein
     * Ticket kann wie früher bei SupportCandy an mehrere Agenten
     * gleichzeitig gehen). Nur NEU hinzugekommene Agenten bekommen eine
     * Benachrichtigung, nicht die, die schon zugewiesen waren - und wer
     * sich selbst zuweist, bekommt dafür keine Mail (unnötig, man weiß ja
     * selbst, was man gerade gemacht hat).
     *
     * $assigned_by: der Benutzer, der die Zuweisung gerade vornimmt (für
     * die Selbst-Zuweisung-Ausnahme oben).
     */
    public static function set_agents( int $ticket_id, array $agent_ids, ?int $assigned_by = null ): void {
        global $wpdb;
        $agent_ids = array_values( array_unique( array_map( 'intval', $agent_ids ) ) );
        $old_agent_ids = self::get_agents( $ticket_id );

        $wpdb->delete( self::table( 'ticket_agents' ), [ 'ticket_id' => $ticket_id ] );
        foreach ( $agent_ids as $agent_id ) {
            $wpdb->insert( self::table( 'ticket_agents' ), [ 'ticket_id' => $ticket_id, 'agent_id' => $agent_id ] );
        }
        $wpdb->update( self::table( 'tickets' ), [ 'date_updated' => current_time( 'mysql' ) ], [ 'id' => $ticket_id ] );

        $newly_added = array_diff( $agent_ids, $old_agent_ids );
        if ( $assigned_by ) {
            $newly_added = array_diff( $newly_added, [ $assigned_by ] );
        }
        if ( $newly_added ) {
            do_action( 'fgr_ts_ticket_assigned', $ticket_id, $newly_added );
        }
    }

    /**
     * Nachträgliches Bearbeiten einer Nachricht/Notiz (nur Admin-Tier, siehe
     * FGR_TS_Capabilities - Rechteprüfung passiert im Admin-Controller).
     * Hinterlässt wie bei einer manuellen Status-Änderung einen sichtbaren
     * Verlaufseintrag, damit nachvollziehbar bleibt, dass editiert wurde.
     */
    public static function update_thread_body( int $thread_id, string $body, ?int $edited_by = null ): void {
        global $wpdb;
        $thread = self::get_thread( $thread_id );
        if ( ! $thread ) {
            return;
        }
        $wpdb->update( self::table( 'threads' ), [ 'body' => $body ], [ 'id' => $thread_id ] );

        if ( $edited_by ) {
            $role = FGR_TS_Capabilities::is_agent( $edited_by ) ? 'agent' : 'customer';
            self::add_thread( (int) $thread['ticket_id'], 'log', $edited_by, $role, 'Nachricht bearbeitet', null, false );
        }
    }

    /**
     * Gleiche Nachricht desselben Autors im selben Ticket in den letzten $seconds Sekunden?
     * Schutz gegen doppeltes Absenden (Doppelklick, Neu laden). Gibt die Thread-ID oder 0 zurück.
     */
    public static function find_recent_duplicate( int $ticket_id, string $type, int $author_id, string $body, int $seconds = 120 ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM ' . self::table( 'threads' ) . ' WHERE ticket_id = %d AND type = %s AND author_id = %d AND body = %s AND date_created >= %s ORDER BY id DESC LIMIT 1',
            $ticket_id, $type, $author_id, $body, wp_date( 'Y-m-d H:i:s', time() - $seconds )
        ) );
    }

    /** Ticket desselben Kunden mit gleichem Betreff in den letzten $seconds Sekunden? Gibt die Ticket-ID oder 0 zurück. */
    public static function find_recent_duplicate_ticket( int $customer_id, string $subject, int $seconds = 120 ): int {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT id FROM ' . self::table( 'tickets' ) . ' WHERE customer_id = %d AND subject = %s AND date_created >= %s ORDER BY id DESC LIMIT 1',
            $customer_id, $subject, wp_date( 'Y-m-d H:i:s', time() - $seconds )
        ) );
    }

    /**
     * Löscht eine einzelne Nachricht oder interne Notiz samt Anhängen und hinterlässt
     * einen Verlaufseintrag. Verlaufseinträge selbst werden nicht gelöscht.
     */
    public static function delete_thread( int $thread_id, int $deleted_by ): bool {
        global $wpdb;
        $thread = self::get_thread( $thread_id );
        if ( ! $thread || ! in_array( $thread['type'], [ 'message', 'note' ], true ) ) {
            return false;
        }
        FGR_TS_Attachment::delete_for_thread( $thread_id );
        $wpdb->delete( self::table( 'threads' ), [ 'id' => $thread_id ] );

        $author = $thread['author_id'] ? get_userdata( (int) $thread['author_id'] ) : null;
        $what   = 'note' === $thread['type'] ? 'Interne Notiz' : 'Nachricht';
        $from   = $author ? ' von ' . $author->display_name : '';
        $when   = mysql2date( 'd.m.Y H:i', $thread['date_created'] );
        self::add_thread( (int) $thread['ticket_id'], 'log', $deleted_by, 'agent', "{$what}{$from} vom {$when} gelöscht", null, false );
        return true;
    }

    /** Löscht ein Ticket komplett (Threads, Agent-Zuweisungen, Anhänge inkl. Dateien). Nur Admin-Tier, siehe FGR_TS_Capabilities. */
    public static function delete( int $ticket_id ): void {
        global $wpdb;
        FGR_TS_Attachment::delete_for_ticket( $ticket_id );
        $wpdb->delete( self::table( 'threads' ), [ 'ticket_id' => $ticket_id ] );
        $wpdb->delete( self::table( 'ticket_agents' ), [ 'ticket_id' => $ticket_id ] );
        $wpdb->delete( self::table( 'tickets' ), [ 'id' => $ticket_id ] );
    }

    /**
     * Weitere Teilnehmer eines Tickets (z.B. Kollegen aus derselben Firma,
     * die ein Admin manuell hinzugefügt hat) - dürfen das Ticket wie der
     * Ersteller sehen und beantworten, siehe FGR_TS_Capabilities.
     */
    public static function get_watchers( int $ticket_id ): array {
        global $wpdb;
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM " . self::table( 'ticket_watchers' ) . " WHERE ticket_id = %d", $ticket_id
        ) ) );
    }

    public static function add_watcher( int $ticket_id, int $user_id ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO " . self::table( 'ticket_watchers' ) . " (ticket_id, user_id) VALUES (%d, %d)",
            $ticket_id, $user_id
        ) );
    }

    public static function remove_watcher( int $ticket_id, int $user_id ): void {
        global $wpdb;
        $wpdb->delete( self::table( 'ticket_watchers' ), [ 'ticket_id' => $ticket_id, 'user_id' => $user_id ] );
    }

    public static function get( int $ticket_id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table( 'tickets' ) . " WHERE id = %d", $ticket_id ), ARRAY_A );
        return $row ?: null;
    }

    public static function get_thread( int $thread_id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table( 'threads' ) . " WHERE id = %d", $thread_id ), ARRAY_A );
        return $row ?: null;
    }

    public static function get_threads( int $ticket_id, bool $include_internal = true ): array {
        global $wpdb;
        $where = $include_internal ? "ticket_id = %d" : "ticket_id = %d AND type = 'message'";
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM " . self::table( 'threads' ) . " WHERE {$where} ORDER BY date_created ASC, id ASC", $ticket_id ), ARRAY_A );
    }

    /**
     * Tickets, die ein Benutzer laut Rechtemodell sehen darf.
     *
     * $filters['orderby']: 'customer' oder 'agent' sortiert nach dem
     * angezeigten Namen (bei mehreren Agenten alphabetisch nach dem ersten);
     * alles andere/leer sortiert wie bisher nach dem letzten Update.
     * $filters['order']: 'asc' oder 'desc' (Default).
     * $filters['search']: Suchbegriff (Ticketnummer, Betreff, Kunde, Nachrichten).
     */
    /**
     * Anzahl der Tickets, die auf eine Antwort von uns warten: neue Tickets
     * (Status "offen") und Kundenantworten ("Warten auf FGR-Antwort").
     * Gleiche Sichtbarkeit wie in der Ticketliste (Admin-Stufe alle,
     * sonst nur zugewiesene). Für die Zahl am Menüpunkt "Tickets".
     */
    public static function count_awaiting_reply( int $user_id ): int {
        global $wpdb;
        if ( ! FGR_TS_Capabilities::is_agent( $user_id ) ) {
            return 0;
        }

        $sql = 'SELECT COUNT(*) FROM ' . self::table( 'tickets' ) . ' t'
             . ' JOIN ' . self::table( 'statuses' ) . ' s ON s.id = t.status_id'
             . " WHERE s.is_closed = 0 AND s.name IN ('offen', 'Warten auf FGR-Antwort')";
        if ( ! FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            $sql = $wpdb->prepare( $sql . ' AND t.id IN (SELECT ticket_id FROM ' . self::table( 'ticket_agents' ) . ' WHERE agent_id = %d)', $user_id );
        }
        return (int) $wpdb->get_var( $sql );
    }

    public static function get_for_user( int $user_id, array $filters = [] ): array {
        global $wpdb;
        $where    = [ '1=1' ];
        $params   = [];
        $select   = 't.*';
        $joins    = '';
        $order_by = 't.date_updated';

        if ( FGR_TS_Capabilities::is_admin_tier( $user_id ) ) {
            // keine Einschränkung
        } elseif ( FGR_TS_Capabilities::is_agent( $user_id ) ) {
            $where[]  = 't.id IN (SELECT ticket_id FROM ' . self::table( 'ticket_agents' ) . ' WHERE agent_id = %d)';
            $params[] = $user_id;
        } else {
            $where[]  = '(t.customer_id = %d OR t.id IN (SELECT ticket_id FROM ' . self::table( 'ticket_watchers' ) . ' WHERE user_id = %d))';
            $params[] = $user_id;
            $params[] = $user_id;
        }

        if ( ! empty( $filters['status_id'] ) ) {
            $where[]  = 't.status_id = %d';
            $params[] = (int) $filters['status_id'];
        }

        // Suche (Backend für Agenten): Ticketnummer, Betreff, Kunde (Name, E-Mail, Login)
        // und Nachrichtentext inkl. interner Notizen. Mehrere Wörter = alle müssen vorkommen.
        $search = trim( (string) ( $filters['search'] ?? '' ) );
        if ( '' !== $search ) {
            if ( preg_match( '/^#?(\d+)$/', $search, $m ) ) {
                $where[]  = '( t.id = %d OR t.legacy_id = %d OR t.subject LIKE %s )';
                $params[] = (int) $m[1];
                $params[] = (int) $m[1];
                $params[] = '%' . $wpdb->esc_like( $m[1] ) . '%';
            } else {
                foreach ( array_slice( preg_split( '/\s+/u', $search ), 0, 8 ) as $word ) {
                    $like     = '%' . $wpdb->esc_like( $word ) . '%';
                    $where[]  = '( t.subject LIKE %s'
                              . ' OR t.customer_id IN (SELECT ID FROM ' . $wpdb->users . ' WHERE display_name LIKE %s OR user_email LIKE %s OR user_login LIKE %s)'
                              . ' OR t.id IN (SELECT ticket_id FROM ' . self::table( 'threads' ) . " WHERE type IN ('message','note') AND body LIKE %s) )";
                    array_push( $params, $like, $like, $like, $like, $like );
                }
            }
        }

        if ( 'customer' === ( $filters['orderby'] ?? '' ) ) {
            $select  .= ', cu.display_name AS sort_customer';
            $joins   .= ' LEFT JOIN ' . $wpdb->users . ' cu ON cu.ID = t.customer_id';
            $order_by = 'sort_customer';
        } elseif ( 'agent' === ( $filters['orderby'] ?? '' ) ) {
            $select  .= ', (SELECT GROUP_CONCAT(au.display_name ORDER BY au.display_name SEPARATOR ", ")'
                      . ' FROM ' . self::table( 'ticket_agents' ) . ' ta'
                      . ' JOIN ' . $wpdb->users . ' au ON au.ID = ta.agent_id'
                      . ' WHERE ta.ticket_id = t.id) AS sort_agent';
            $order_by = 'sort_agent';
        }

        $order = 'asc' === strtolower( $filters['order'] ?? '' ) ? 'ASC' : 'DESC';

        $sql = "SELECT {$select} FROM " . self::table( 'tickets' ) . " t{$joins} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$order_by} {$order}";
        if ( $params ) {
            $sql = $wpdb->prepare( $sql, $params );
        }
        return $wpdb->get_results( $sql, ARRAY_A );
    }

    /**
     * Nachrichtentext fürs Anzeigen aufbereiten. Mehrfache Leerzeilen
     * (3+ Zeilenumbrüche hintereinander, häufig in migrierten/eingefügten
     * Texten) werden auf einen normalen Absatzumbruch reduziert - sonst
     * erzeugt wpautop() dafür einen zusätzlichen leeren Absatz, der mit
     * dem globalen Theme-Absatzabstand (30px) riesige Lücken reißt.
     */
    public static function format_body( string $body ): string {
        // Agenten-Nachrichten aus dem Editor sind mit <br> gespeichert.
        // Für wpautop() in echte Zeilenumbrüche zurückwandeln: einmal Enter
        // = neue Zeile, zweimal oder öfter = neuer Absatz.
        $body = (string) preg_replace( '#[ \t]*<br\s*/?>[ \t]*\r?\n?#i', "\n", $body );
        $body = str_replace( [ "\r\n", "\r" ], "\n", $body );
        $body = preg_replace( '/\n{3,}/', "\n\n", trim( $body ) );
        $html = wp_kses_post( wpautop( $body ) );
        // Manche (v.a. migrierte) Nachrichten haben bereits fertiges HTML
        // mit leeren Absätzen (<p>&nbsp;</p>) statt reiner Textzeilen -
        // die obige Zeilen-Normalisierung greift dann nicht, also zur
        // Sicherheit auch leere Absätze im Ergebnis-HTML entfernen.
        return preg_replace( '/<p>(\s|&nbsp;|&#160;)*<\/p>/i', '', $html );
    }
}
