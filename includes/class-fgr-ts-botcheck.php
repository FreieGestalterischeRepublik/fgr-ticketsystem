<?php
defined( 'ABSPATH' ) || exit;

/**
 * Bot-Schutz für die Kunden-Selbstregistrierung. Bewusst eigenständig, damit
 * er auch ohne FGR Antispam greift (gleiche Muster wie dort). Ist FGR
 * Antispam ab 1.10.0 aktiv, kommen dessen Prüfung auf Wegwerf-Adressen und
 * dessen Protokoll dazu (siehe antispam() und passed()).
 *
 * Anlass (Dezember 2026): Bots mit echtem Browser legten täglich Konten an -
 * Formular ca. 1 Sekunde nach dem Laden abgeschickt, Browserkennung mit
 * führendem Anführungszeichen, Name aus zufälligen Buchstaben.
 */
class FGR_TS_Botcheck {

    const F_HONEY     = 'fgr_ts_website';
    const F_TIME      = 'fgr_ts_t';
    const F_SIG       = 'fgr_ts_s';
    const MIN_SECONDS = 4;
    const MAX_AGE     = DAY_IN_SECONDS;
    const IP_LIMIT    = 5; // Registrierungen pro IP und Stunde

    /** Versteckte Felder für das Registrierungsformular. */
    public static function fields(): string {
        $t = time();
        return '<input type="hidden" name="' . self::F_TIME . '" value="' . $t . '">'
            . '<input type="hidden" name="' . self::F_SIG . '" value="' . esc_attr( self::sign( $t ) ) . '">'
            . '<p aria-hidden="true" style="position:absolute!important;left:-9999px!important;width:1px!important;height:1px!important;overflow:hidden!important">'
            . '<label>Dieses Feld bitte leer lassen <input type="text" name="' . self::F_HONEY . '" value="" tabindex="-1" autocomplete="off"></label></p>';
    }

    /**
     * Prüft eine Registrierung. Gibt die Kennung der ersten zutreffenden
     * Regel zurück, sonst ''.
     *
     * @param array  $raw  Formularfelder ohne Backslashes
     * @param string $name eingegebener Name
     * @param string $ua   Browserkennung ohne Backslashes
     */
    public static function check( array $raw, string $name, string $ua, ?int $now = null ): string {
        $now = $now ?? time();

        if ( '' !== self::field( $raw, self::F_HONEY ) ) {
            return 'honeypot';
        }

        // Kein echter Browser schickt eine leere oder in Anführungszeichen gesetzte Kennung.
        $ua = trim( $ua );
        if ( '' === $ua || '"' === $ua[0] || "'" === $ua[0] ) {
            return 'bad_ua';
        }

        $t = self::field( $raw, self::F_TIME );
        if ( ! ctype_digit( $t ) || ! hash_equals( self::sign( (int) $t ), self::field( $raw, self::F_SIG ) )
            || (int) $t > $now + 60 || $now - (int) $t > self::MAX_AGE ) {
            return 'no_token';
        }
        if ( $now - (int) $t < self::MIN_SECONDS ) {
            return 'too_fast';
        }

        if ( self::is_gibberish( $name ) ) {
            return 'gibberish';
        }
        return '';
    }

    /**
     * Zufällige Buchstabenfolge („fqsumUJxvTimBNzwyGe“): ein einziges Wort ab
     * 12 Buchstaben, in dem mindestens dreimal ein Großbuchstabe auf einen
     * Kleinbuchstaben folgt.
     */
    public static function is_gibberish( string $name ): bool {
        $name = trim( $name );
        return preg_match( '/^[A-Za-z]{12,}$/', $name ) && preg_match_all( '/[a-z](?=[A-Z])/', $name ) >= 3;
    }

    /** Zählt einen Versuch dieser IP; false, wenn das Stundenlimit erreicht ist. Gespeichert wird nur ein Hash. */
    public static function allow_ip( string $ip ): bool {
        if ( '' === $ip ) {
            return true;
        }
        $key   = 'fgr_ts_reg_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
        $cut   = time() - HOUR_IN_SECONDS;
        $times = array_values( array_filter( (array) get_transient( $key ), function ( $t ) use ( $cut ) {
            return (int) $t > $cut;
        } ) );
        if ( count( $times ) >= self::IP_LIMIT ) {
            return false;
        }
        $times[] = time();
        set_transient( $key, $times, HOUR_IN_SECONDS );
        return true;
    }

    /** Gibt das Ergebnis an FGR Antispam weiter (Protokoll, Wegwerf-Adressen). Ohne das Plugin bleibt $rule unverändert. */
    public static function antispam( string $email, string $rule, array $raw ): string {
        if ( ! is_callable( [ 'FGR_AS_Woo', 'check_ticket_registration' ] ) ) {
            return $rule;
        }
        return FGR_AS_Woo::check_ticket_registration( $email, $rule, self::seconds( $raw ) );
    }

    /** Angelegtes Konto im Protokoll von FGR Antispam vermerken (nur wenn dort eingeschaltet). */
    public static function passed( string $email, array $raw ): void {
        if ( is_callable( [ 'FGR_AS_Woo', 'log_ticket_registration' ] ) ) {
            FGR_AS_Woo::log_ticket_registration( $email, 'passed', self::seconds( $raw ) );
        }
    }

    /** Sekunden zwischen Laden und Absenden, null ohne gültigen Zeitstempel. */
    private static function seconds( array $raw ): ?int {
        $t = self::field( $raw, self::F_TIME );
        if ( ! ctype_digit( $t ) || ! hash_equals( self::sign( (int) $t ), self::field( $raw, self::F_SIG ) ) ) {
            return null;
        }
        return max( 0, time() - (int) $t );
    }

    private static function field( array $raw, string $key ): string {
        return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? trim( (string) $raw[ $key ] ) : '';
    }

    private static function sign( int $t ): string {
        return hash_hmac( 'sha256', 'fgr-ts-register|' . $t, wp_salt( 'nonce' ) );
    }
}
