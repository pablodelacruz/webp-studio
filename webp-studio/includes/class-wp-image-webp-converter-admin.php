<?php
/**
 * Admin screen for WebP Studio.
 *
 * @package webp-studio
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Renders the tabbed settings screen and owns its assets.
 *
 * The conversion engine stays in WP_Image_WebP_Converter. This class only reads
 * state from it and talks to its AJAX endpoints; it never converts anything.
 */
class WP_Image_WebP_Converter_Admin {

    /**
     * Engine instance.
     *
     * @var WP_Image_WebP_Converter
     */
    private $plugin;

    /**
     * Admin page hook returned by add_options_page().
     *
     * @var string
     */
    private $hook_suffix = '';

    /**
     * Constructor.
     *
     * @param WP_Image_WebP_Converter $plugin Engine instance.
     */
    public function __construct( $plugin ) {
        $this->plugin = $plugin;

        add_action( 'admin_menu', array( $this, 'add_page' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
    }

    /**
     * Registers the settings page.
     */
    public function add_page() {
        $hook = add_options_page(
            __( 'WebP Studio', 'webp-studio' ),
            __( 'WebP Studio', 'webp-studio' ),
            'manage_options',
            'webp-studio',
            array( $this, 'render' )
        );

        // add_options_page() returns the hook suffix, but only when a page is actually
        // added; it returns false if the menu entry was rejected. Guarding keeps
        // enqueue() from comparing against an empty string and loading on every screen.
        $this->hook_suffix = is_string( $hook ) ? $hook : '';
    }

    /**
     * Adds a settings link next to the plugin on the Plugins screen.
     *
     * This is a filter, not an action, and WordPress only fires it once the page is
     * actually being rendered, so the capability check below always has a real user to
     * evaluate. The link is prepended so it sits before "Desactivar", where the eye
     * lands first.
     *
     * @param array $links Existing action links.
     * @return array
     */
    public function add_settings_action_link( $links ) {
        if ( ! is_array( $links ) ) {
            $links = array();
        }

        if ( ! current_user_can( 'manage_options' ) ) {
            return $links;
        }

        // Never emit a link to a page that was not registered. A rejected add_options_page()
        // would otherwise leave a dead URL in the Plugins list.
        if ( '' === $this->hook_suffix ) {
            return $links;
        }

        array_unshift(
            $links,
            sprintf(
                '<a href="%s">%s</a>',
                esc_url( admin_url( 'options-general.php?page=webp-studio' ) ),
                esc_html__( 'Ajustes', 'webp-studio' )
            )
        );

        return $links;
    }

    /**
     * Loads assets on this screen only.
     *
     * Scoped by the page hook suffix, so neither file is requested anywhere else in
     * wp-admin.
     */
    public function enqueue( $hook_suffix ) {
        if ( $hook_suffix !== $this->hook_suffix ) {
            return;
        }

        $dir = plugin_dir_path( __DIR__ );
        $url = plugin_dir_url( __DIR__ );

        wp_enqueue_style(
            'wp-image-webp-converter-admin',
            $url . 'assets/css/webp-studio-admin.css',
            array(),
            $this->version( $dir . 'assets/css/webp-studio-admin.css' )
        );

        wp_enqueue_script(
            'wp-image-webp-converter-admin',
            $url . 'assets/js/webp-studio-admin.js',
            array( 'jquery' ),
            $this->version( $dir . 'assets/js/webp-studio-admin.js' ),
            true
        );

        wp_localize_script(
            'wp-image-webp-converter-admin',
            'wpsStudio',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'webp_converter_for_news' ),
                'l10n'    => $this->strings(),
                'lighten' => $this->plugin->lighten()->get_progress(),
            )
        );
    }

    /**
     * File modification time as cache-busting version.
     *
     * @param string $path Absolute path.
     * @return string
     */
    private function version( $path ) {
        return file_exists( $path ) ? (string) filemtime( $path ) : '1.0.0';
    }

    /**
     * Explanations of why originals cannot be checked yet, by blocker key.
     *
     * One list for the server render and the script, so both say the same thing.
     * %d and %s are filled in by the caller.
     *
     * @return array
     */
    private function purge_blocker_strings() {
        return array(
            'rewrite_pending' => __( 'Quedan %d entradas por actualizar. Termina el paso 3 antes de borrar originales: un contenido que aún apunta al .jpg se quedaría sin imagen.', 'webp-studio' ),
            'content_changed' => __( 'Se acaba de actualizar contenido y la última revisión ya no vale. Vuelve a buscar enlaces antiguos desde cero (paso 3).', 'webp-studio' ),
            'options_skipped' => __( 'La última revisión no incluyó las opciones del sitio. Vuelve a buscar enlaces antiguos desde cero (paso 3).', 'webp-studio' ),
            'scan_incomplete' => __( 'Todavía no se ha revisado todo el contenido, así que no se borrará nada. Pulsa "Buscar enlaces antiguos" (paso 3) y espera a que termine.', 'webp-studio' ),
            'other'           => __( 'La última revisión falló (%s), así que no se borrará nada. Vuelve a buscar enlaces antiguos desde cero (paso 3).', 'webp-studio' ),
        );
    }

    /**
     * Key of the reason originals cannot be checked now, '' when nothing blocks.
     *
     * @param array $purge Purge state from the queue.
     * @return string
     */
    private function purge_blocker_key( array $purge ) {
        if ( empty( $purge['pending'] ) ) {
            return '';
        }

        if ( ! empty( $purge['openRewrite'] ) ) {
            return 'rewrite_pending';
        }

        if ( ! empty( $purge['ready'] ) ) {
            return '';
        }

        return ! empty( $purge['blocker'] ) ? (string) $purge['blocker'] : 'scan_incomplete';
    }

    /**
     * Translatable strings used by the admin JavaScript.
     *
     * @return array
     */
    private function strings() {
        return array(
            'stateIdle'            => __( 'Sin trabajo en curso', 'webp-studio' ),
            'statePreparing'       => __( 'Preparando', 'webp-studio' ),
            'stateQueued'          => __( 'En cola', 'webp-studio' ),
            'stateRunning'         => __( 'En curso', 'webp-studio' ),
            'stateDone'            => __( 'Completado', 'webp-studio' ),
            'stateDoneWithIssues'  => __( 'Completado con incidencias', 'webp-studio' ),
            'stateFailed'          => __( 'Fallido', 'webp-studio' ),
            'stateMisconfigured'   => __( 'Ajustes por revisar', 'webp-studio' ),
            'stateUnknown'         => __( 'Estado no verificable', 'webp-studio' ),
            'runProgress'          => __( 'Procesadas %1$d de %2$d imágenes.', 'webp-studio' ),
            'convertN'             => __( 'Convertir %d imágenes', 'webp-studio' ),
            'convertOne'           => __( 'Convertir 1 imagen', 'webp-studio' ),
            'convertedAll'         => __( 'Biblioteca convertida', 'webp-studio' ),
            'never'                => __( 'Nunca', 'webp-studio' ),
            'connectionLost'       => __( 'Se perdió la conexión con el servidor. El trabajo puede seguir en curso; reintentando.', 'webp-studio' ),
            'networkError'         => __( 'No se pudo contactar con el servidor.', 'webp-studio' ),
            'genericError'         => __( 'Error desconocido.', 'webp-studio' ),
            'noActivity'           => __( 'Todavía no hay actividad registrada.', 'webp-studio' ),
            'showMore'             => __( 'Ver más', 'webp-studio' ),
            'previewGenerating'    => __( 'Generando ejemplo…', 'webp-studio' ),
            'previewFailed'        => __( 'No se pudo generar la vista previa.', 'webp-studio' ),
            'previewSaving'        => __( 'Ahorras %1$d%% frente al mismo JPEG (%2$s a %3$s).', 'webp-studio' ),
            'previewHeavier'       => __( 'Pesa %1$d%% más que el mismo JPEG (%2$s). Baja la calidad si quieres aligerarlo.', 'webp-studio' ),
            'previewSame'          => __( 'Mismo tamaño que el JPEG equivalente.', 'webp-studio' ),
            'confirmConvert'       => __( 'Se convertirán %d imágenes con los ajustes guardados.', 'webp-studio' ),
            'confirmQuality'       => __( 'Calidad: %d.', 'webp-studio' ),
            'confirmMaxSize'       => __( 'Tamaño máximo: %d px.', 'webp-studio' ),
            'confirmIrreversible'  => __( 'Está activado eliminar los originales: se borrarán para siempre. Asegúrate de tener una copia de seguridad.', 'webp-studio' ),
            'confirmClearLog'      => __( 'Se vaciará el registro de actividad. ¿Continuar?', 'webp-studio' ),
            'unsavedChanges'       => __( 'Hay cambios sin guardar.', 'webp-studio' ),

            // Rewrite queue.
            'queueConfirmEnqueue'  => __( 'Se revisará todo el contenido del sitio en busca de enlaces antiguos. Solo se lee: no se cambia nada todavía. ¿Continuar?', 'webp-studio' ),
            'queueConfirmProcess'  => __( 'Se cambiarán los enlaces en el contenido. Antes de cada cambio se guarda el valor anterior, así que se puede deshacer. ¿Continuar?', 'webp-studio' ),
            'queueConfirmRollback' => __( 'Se restaurará el valor anterior de la última entrada actualizada. ¿Continuar?', 'webp-studio' ),
            'queuePurgeConfirm'    => __( 'Confirmo que perderé la posibilidad de deshacer los cambios de enlaces. ¿Purgar el historial?', 'webp-studio' ),
            'queuePurgeOriginalsConfirm' => __( 'Se revisará todo el contenido y se borrará cada original que nada use. Los que sigan en uso se conservan. Esto no se puede deshacer. ¿Continuar?', 'webp-studio' ),
            'queueProgress'        => __( 'Revisadas %1$d de %2$d entradas.', 'webp-studio' ),
            'queueSummary'         => __( '%1$d omitidas, %2$d con error. Búsqueda: %3$s.', 'webp-studio' ),
            'queueLast'            => __( 'Último cambio: entrada #%1$d, %2$d URLs, %3$s.', 'webp-studio' ),
            'updateN'              => __( 'Actualizar %d entradas', 'webp-studio' ),
            'updateNone'           => __( 'Actualizar entradas', 'webp-studio' ),
            'updateOne'            => __( 'Actualizar 1 entrada', 'webp-studio' ),
            'queueScanPhase'       => array(
                'post'     => __( 'entradas', 'webp-studio' ),
                'postmeta' => __( 'campos personalizados', 'webp-studio' ),
                'option'   => __( 'opciones', 'webp-studio' ),
                'refs'     => __( 'referencias', 'webp-studio' ),
                'done'     => __( 'terminada', 'webp-studio' ),
            ),
            'purgeBlocked'         => $this->purge_blocker_strings(),
            'queueReasons'         => $this->queue_reason_labels(),
            'refsAt'               => __( 'Última revisión completa del contenido: %s. Lo guardado después no está comprobado.', 'webp-studio' ),
            'refsNone'             => __( 'Todavía no se ha revisado todo el contenido, así que no hay nada comprobado.', 'webp-studio' ),

            // Lightening.
            'lightenRunning'       => __( 'Aligerando en segundo plano…', 'webp-studio' ),
            'lightenDone'          => __( 'Terminado.', 'webp-studio' ),
            'lightenStopped'       => __( 'Detenido.', 'webp-studio' ),
            'lightenNone'          => __( 'Todavía no se ha revisado nada.', 'webp-studio' ),
            'lightenProgress'      => __( 'Revisadas %1$d de %2$d · %3$d aligeradas · %4$s recuperados', 'webp-studio' ),
            'lightenFailed'        => __( ' · %d con error', 'webp-studio' ),
            'lightenWaiting'       => __( 'Hay otra ejecución en curso. Reintentando…', 'webp-studio' ),
            'undoN'                => __( 'Deshacer (restaurar %d copias)', 'webp-studio' ),
            'undoOne'              => __( 'Deshacer (restaurar 1 copia)', 'webp-studio' ),
            'confirmRestore'       => __( 'Se restaurarán %d imágenes a como estaban antes de aligerarlas. ¿Continuar?', 'webp-studio' ),
            'restoring'            => __( 'Restaurando… quedan %d.', 'webp-studio' ),
            'confirmPurgeBackups'  => __( 'Se borrarán %d copias. Después no podrás deshacer el aligerado y puede que fueran la única versión en calidad completa. Esto no se puede deshacer. ¿Continuar?', 'webp-studio' ),
            'purgingBackups'       => __( 'Borrando copias… quedan %d.', 'webp-studio' ),
            'backupsSome'          => __( 'Copias guardadas: %1$d (%2$s en disco).', 'webp-studio' ),
            'backupsCount'         => __( 'Copias guardadas: %d.', 'webp-studio' ),
            'backupsNone'          => __( 'No hay copias.', 'webp-studio' ),
        );
    }

    /**
     * Registers the option and its sanitizer. The fields are printed by the callbacks
     * below, straight into the form, so no settings section (and no empty table
     * column) is involved.
     */
    public function register_settings() {
        register_setting(
            'wp_image_webp_converter_options_group',
            WP_Image_WebP_Converter::OPTION_NAME,
            array( $this->plugin, 'sanitize_options' )
        );
    }

    /**
     * Automatic conversion field.
     */
    public function field_enabled_cb() {
        $options = $this->plugin->get_options();
        ?>
        <div class="wps-field">
            <label class="wps-check" for="wps-enabled">
                <input type="checkbox" id="wps-enabled" aria-describedby="wps-enabled-hint"
                    name="<?php echo esc_attr( WP_Image_WebP_Converter::OPTION_NAME ); ?>[enabled]"
                    value="1" <?php checked( ! empty( $options['enabled'] ) ); ?> />
                <span class="wps-field__label"><?php esc_html_e( 'Conversión automática', 'webp-studio' ); ?></span>
            </label>
            <span class="wps-field__hint" id="wps-enabled-hint">
                <?php esc_html_e( 'Convierte y aligera las imágenes nuevas al subirlas.', 'webp-studio' ); ?>
            </span>
        </div>
        <?php
    }

    /**
     * Prints a row of preset buttons for a number input.
     *
     * Presets are UI shortcuts only: they never write the option until the form is saved.
     *
     * @param string $target Input data-control value.
     * @param array  $presets value => label.
     */
    private function render_presets( $target, array $presets ) {
        echo '<div class="wps-presets">';
        foreach ( $presets as $value => $label ) {
            printf(
                '<button type="button" class="wps-btn" data-preset="%1$s" data-target="%2$s" aria-pressed="false">%3$s</button>',
                esc_attr( $value ),
                esc_attr( $target ),
                esc_html( $label )
            );
        }
        echo '</div>';
    }

    /**
     * Quality field: slider, number input and presets.
     */
    public function field_quality_cb() {
        $options = $this->plugin->get_options();
        $quality = isset( $options['quality'] ) ? (int) $options['quality'] : 88;
        $max     = WP_Image_WebP_Converter::MAX_QUALITY;
        $quality = max( 0, min( $max, $quality ) );
        ?>
        <div class="wps-field">
            <label class="wps-field__label" for="wps-quality-slider">
                <?php esc_html_e( 'Calidad WebP', 'webp-studio' ); ?>
            </label>

            <div class="wps-quality">
                <div class="wps-quality__slider">
                    <input type="range" id="wps-quality-slider" data-control="quality-slider"
                        min="0" max="<?php echo esc_attr( $max ); ?>" step="1" value="<?php echo esc_attr( $quality ); ?>"
                        aria-describedby="wps-quality-hint" />
                    <div class="wps-quality__ticks" aria-hidden="true">
                        <span><?php esc_html_e( 'Menor tamaño', 'webp-studio' ); ?></span>
                        <span><?php esc_html_e( 'Mayor calidad', 'webp-studio' ); ?></span>
                    </div>
                </div>
                <input type="number" class="wps-number" data-control="quality-number"
                    name="<?php echo esc_attr( WP_Image_WebP_Converter::OPTION_NAME ); ?>[quality]"
                    min="0" max="<?php echo esc_attr( $max ); ?>" step="1" value="<?php echo esc_attr( $quality ); ?>"
                    aria-label="<?php esc_attr_e( 'Calidad WebP, valor numérico', 'webp-studio' ); ?>" />
            </div>

            <?php
            $this->render_presets(
                'quality-number',
                array(
                    75 => __( 'Más ligera · 75', 'webp-studio' ),
                    88 => __( 'Recomendada · 88', 'webp-studio' ),
                    $max => __( 'Máxima · 95', 'webp-studio' ),
                )
            );
            ?>

            <span class="wps-field__hint" id="wps-quality-hint">
                <?php esc_html_e( 'Más calidad, archivos más pesados. El máximo es 95.', 'webp-studio' ); ?>
            </span>
        </div>
        <?php
    }

    /**
     * Maximum size field.
     */
    public function field_max_size_cb() {
        $options = $this->plugin->get_options();
        $size    = isset( $options['max_size'] ) ? (int) $options['max_size'] : 0;
        ?>
        <div class="wps-field">
            <label class="wps-field__label" for="wps-max-size">
                <?php esc_html_e( 'Tamaño máximo (px)', 'webp-studio' ); ?>
            </label>

            <div class="wps-quality">
                <input type="number" class="wps-number wps-number--wide" id="wps-max-size" data-control="max-size"
                    name="<?php echo esc_attr( WP_Image_WebP_Converter::OPTION_NAME ); ?>[max_size]"
                    min="0" max="10000" step="1" value="<?php echo esc_attr( $size ); ?>"
                    aria-describedby="wps-max-size-hint" />
            </div>

            <?php
            $this->render_presets(
                'max-size',
                array(
                    1200 => '1200',
                    1600 => '1600',
                    2048 => '2048',
                    0    => __( 'Sin límite', 'webp-studio' ),
                )
            );
            ?>

            <span class="wps-field__hint" id="wps-max-size-hint">
                <?php esc_html_e( 'Lado mayor de la imagen. 0 = sin límite. Recomendado: 1600.', 'webp-studio' ); ?>
            </span>
        </div>
        <?php
    }

    /**
     * Originals policy field.
     */
    public function field_delete_original_cb() {
        $options = $this->plugin->get_options();
        $delete  = ! empty( $options['delete_original'] );
        $name    = WP_Image_WebP_Converter::OPTION_NAME . '[delete_original]';
        ?>
        <fieldset class="wps-field wps-fieldset">
            <legend class="wps-field__label"><?php esc_html_e( 'Archivos originales', 'webp-studio' ); ?></legend>

            <label class="wps-check">
                <input type="radio" name="<?php echo esc_attr( $name ); ?>" value="0"
                    data-control="delete-original" <?php checked( ! $delete ); ?> />
                <?php esc_html_e( 'Conservar originales', 'webp-studio' ); ?>
            </label>

            <label class="wps-check">
                <input type="radio" name="<?php echo esc_attr( $name ); ?>" value="1"
                    data-control="delete-original" <?php checked( $delete ); ?> />
                <?php esc_html_e( 'Eliminar después de convertir', 'webp-studio' ); ?>
            </label>

            <div class="wps-notice wps-notice--warning" id="wps-originals-warning" <?php echo $delete ? '' : 'hidden'; ?>>
                <p><?php esc_html_e( 'Los originales se borran para siempre y un WebP no puede volver a JPG o PNG. Haz una copia de seguridad de la carpeta de subidas antes de convertir tu biblioteca.', 'webp-studio' ); ?></p>
            </div>
        </fieldset>
        <?php
    }

    /**
     * Live quality preview.
     */
    public function render_preview() {
        $sample = $this->plugin->get_sample_image();
        ?>
        <div class="wps-card">
            <h2><?php esc_html_e( 'Vista previa', 'webp-studio' ); ?></h2>

            <?php if ( $sample ) : ?>
                <div class="wps-preview">
                    <div class="wps-preview__grid">
                        <figure class="wps-preview__figure">
                            <img src="<?php echo esc_url( $sample['url'] ); ?>"
                                alt="<?php echo esc_attr( $sample['label'] ); ?>" />
                            <figcaption class="wps-preview__caption">
                                <?php esc_html_e( 'Original (PNG)', 'webp-studio' ); ?>
                            </figcaption>
                        </figure>

                        <figure class="wps-preview__figure" data-preview="figure">
                            <img data-preview="image" src="<?php echo esc_url( $sample['url'] ); ?>"
                                alt="<?php esc_attr_e( 'Vista previa en WebP', 'webp-studio' ); ?>" />
                            <figcaption class="wps-preview__caption">
                                <span class="wps-badge">WebP</span>
                                <span data-preview="size">—</span>
                            </figcaption>
                        </figure>
                    </div>

                    <p class="wps-preview__delta" data-preview="delta"></p>
                    <p class="wps-preview__status" data-preview="status" role="status"></p>
                </div>
            <?php else : ?>
                <p class="wps-preview__status">
                    <?php esc_html_e( 'No se pudo generar la imagen de ejemplo.', 'webp-studio' ); ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * One metric tile.
     *
     * @param string $label Visible label.
     * @param mixed  $value Value.
     * @param string $attr  Full attribute for the value element, e.g. data-metric="total".
     * @param string $class Modifier class.
     */
    private function metric( $label, $value, $attr, $class = '' ) {
        printf(
            '<div class="wps-metric %1$s"><span class="wps-metric__value" %2$s>%3$s</span><span class="wps-metric__label">%4$s</span></div>',
            esc_attr( $class ),
            $attr, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attribute from this file.
            esc_html( $value ),
            esc_html( $label )
        );
    }

    /**
     * Library summary. Only on the Biblioteca tab.
     *
     * @param array $status Status payload.
     */
    private function render_summary( array $status ) {
        $percent = (int) $status['coverage'];
        ?>
        <section class="wps-card" aria-labelledby="wps-summary-title">
            <h2 id="wps-summary-title"><?php esc_html_e( 'Tu biblioteca', 'webp-studio' ); ?></h2>

            <div class="wps-grid wps-grid--metrics">
                <?php
                $this->metric( __( 'Total', 'webp-studio' ), $status['total'], 'data-metric="total"' );
                $this->metric( __( 'En WebP', 'webp-studio' ), $status['converted'], 'data-metric="converted"', 'wps-metric--done' );
                $this->metric( __( 'Sin convertir', 'webp-studio' ), $status['pending'], 'data-metric="pending"', 'wps-metric--pending' );
                ?>
            </div>

            <div class="wps-coverage" role="progressbar" aria-valuemin="0" aria-valuemax="100"
                aria-valuenow="<?php echo esc_attr( $percent ); ?>"
                aria-label="<?php esc_attr_e( 'Porcentaje de la biblioteca en WebP', 'webp-studio' ); ?>">
                <div class="wps-coverage__fill<?php echo $percent >= 100 ? ' is-complete' : ''; ?>" style="width:<?php echo esc_attr( $percent ); ?>%"></div>
            </div>

            <p class="wps-summary__line">
                <span><?php esc_html_e( 'de la biblioteca está en WebP', 'webp-studio' ); ?></span>
                <strong class="wps-summary__percent"><?php echo esc_html( $percent ); ?>%</strong>
            </p>

            <p class="wps-card__hint">
                <?php esc_html_e( 'Se cuentan imágenes de la biblioteca, no archivos ni miniaturas.', 'webp-studio' ); ?>
                <?php esc_html_e( 'Los trabajos siguen en segundo plano aunque cierres la página. Dependen de las visitas al sitio: con poco tráfico avanzan más despacio.', 'webp-studio' ); ?>
            </p>
        </section>
        <?php
    }

    /**
     * Renders the screen.
     */
    public function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'No tienes permisos para acceder a esta página.', 'webp-studio' ) );
        }

        $status  = $this->plugin->build_status_payload();
        $webp_ok = $this->plugin->editor_supports_webp();
        $pending = (int) $status['pending'];
        ?>
        <div class="wrap">
            <div class="wps-admin">

                <header class="wps-header">
                    <h1><?php esc_html_e( 'WebP Studio', 'webp-studio' ); ?></h1>
                    <span class="wps-header__badge">
                        <?php
                        printf(
                            /* translators: %s: plugin version. */
                            esc_html__( 'versión %s', 'webp-studio' ),
                            esc_html( $this->plugin->get_version() )
                        );
                        ?>
                    </span>
                </header>

                <?php if ( ! $webp_ok ) : ?>
                    <div class="wps-notice wps-notice--danger">
                        <p><?php esc_html_e( 'Este servidor no puede generar imágenes WebP. El plugin no podrá convertir nada hasta que se instale una biblioteca compatible.', 'webp-studio' ); ?></p>
                    </div>
                <?php elseif ( 'misconfigured' === $status['state'] ) : ?>
                    <div class="wps-notice wps-notice--danger">
                        <p><?php echo esc_html( $status['message'] ); ?></p>
                    </div>
                <?php endif; ?>

                <nav class="wps-nav" role="tablist" aria-label="<?php esc_attr_e( 'Secciones de WebP Studio', 'webp-studio' ); ?>">
                    <button type="button" class="wps-nav__tab" role="tab" data-tab="settings"
                        id="wps-tab-settings" aria-controls="wps-panel-settings"
                        aria-selected="true" tabindex="0">
                        <?php esc_html_e( 'Ajustes', 'webp-studio' ); ?>
                    </button>
                    <button type="button" class="wps-nav__tab" role="tab" data-tab="library"
                        id="wps-tab-library" aria-controls="wps-panel-library"
                        aria-selected="false" tabindex="-1">
                        <?php esc_html_e( 'Biblioteca', 'webp-studio' ); ?>
                        <span class="wps-nav__count" data-tab-count="pending" <?php echo $pending > 0 ? '' : 'hidden'; ?>>
                            <span data-tab-count-n><?php echo esc_html( $pending ); ?></span>
                            <span class="wps-visually-hidden"><?php esc_html_e( 'imágenes sin convertir', 'webp-studio' ); ?></span>
                        </span>
                    </button>
                    <button type="button" class="wps-nav__tab" role="tab" data-tab="activity"
                        id="wps-tab-activity" aria-controls="wps-panel-activity"
                        aria-selected="false" tabindex="-1">
                        <?php esc_html_e( 'Actividad', 'webp-studio' ); ?>
                    </button>
                </nav>

                <div class="wps-panel" data-panel="settings" id="wps-panel-settings" role="tabpanel"
                    aria-labelledby="wps-tab-settings" tabindex="0">
                    <?php $this->render_settings_panel(); ?>
                </div>

                <div class="wps-panel" data-panel="library" id="wps-panel-library" role="tabpanel"
                    aria-labelledby="wps-tab-library" tabindex="0" hidden>
                    <?php $this->render_library_panel( $status ); ?>
                </div>

                <div class="wps-panel" data-panel="activity" id="wps-panel-activity" role="tabpanel"
                    aria-labelledby="wps-tab-activity" tabindex="0" hidden>
                    <?php $this->render_activity_panel( $status ); ?>
                </div>

            </div>
        </div>
        <?php
    }

    /**
     * Ajustes: the form next to the preview.
     */
    private function render_settings_panel() {
        ?>
        <div class="wps-grid wps-grid--split">
            <div class="wps-card">
                <h2><?php esc_html_e( 'Al subir imágenes', 'webp-studio' ); ?></h2>

                <form method="post" action="options.php" data-form="settings">
                    <?php
                    settings_fields( 'wp_image_webp_converter_options_group' );
                    $this->field_enabled_cb();
                    $this->field_quality_cb();
                    $this->field_max_size_cb();
                    $this->field_delete_original_cb();
                    ?>

                    <p class="wps-feedback" data-role="dirty" role="status"></p>

                    <div class="wps-actions">
                        <?php submit_button( __( 'Guardar ajustes', 'webp-studio' ), 'primary', 'submit', false ); ?>
                    </div>
                    <p class="wps-card__hint">
                        <?php esc_html_e( 'Guardar no cambia las imágenes que ya tienes: eso se hace en Biblioteca.', 'webp-studio' ); ?>
                    </p>
                </form>
            </div>

            <?php $this->render_preview(); ?>
        </div>
        <?php
    }

    /**
     * Biblioteca: the summary and the four steps.
     *
     * @param array $status Status payload.
     */
    private function render_library_panel( array $status ) {
        $options = $this->plugin->get_options();
        $queue   = $this->plugin->queue()->get_progress();
        $lighten = $this->plugin->lighten()->get_progress();

        $this->render_summary( $status );
        ?>
        <ol class="wps-steps">
            <?php
            $this->render_step_convert( $status, $options );
            $this->render_step_lighten( $lighten );
            $this->render_step_links( $queue );
            $this->render_step_free( $queue, $lighten, $options );
            ?>
        </ol>
        <?php
    }

    /**
     * Opens a step card.
     *
     * @param string $key   Step key.
     * @param string $title Title with its number.
     * @param string $why   One-sentence purpose.
     * @param string $extra Extra attributes for the <li>.
     */
    private function step_open( $key, $title, $why, $extra = '' ) {
        $tag = 'free' === $key
            ? '<span class="wps-step__tag">' . esc_html__( 'No se puede deshacer', 'webp-studio' ) . '</span>'
            : '';

        printf(
            '<li class="wps-card wps-step%1$s" data-step="%2$s" %3$s><div class="wps-step__head"><h2 class="wps-step__title">%4$s</h2>%6$s</div><p class="wps-step__why">%5$s</p>',
            'free' === $key ? ' wps-step--danger' : '',
            esc_attr( $key ),
            $extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr() by the callers.
            esc_html( $title ),
            esc_html( $why ),
            $tag // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
        );
    }

    /**
     * Step 1: convert.
     *
     * @param array $status  Status payload.
     * @param array $options Saved options, which are what a run uses.
     */
    private function render_step_convert( array $status, array $options ) {
        $pending = (int) $status['pending'];

        $this->step_open(
            'convert',
            __( '1. Convertir a WebP', 'webp-studio' ),
            __( 'Convierte los JPG, PNG y GIF que aún no son WebP, con los ajustes guardados.', 'webp-studio' ),
            sprintf(
                'data-delete-original="%1$d" data-quality="%2$d" data-max-size="%3$d"',
                empty( $options['delete_original'] ) ? 0 : 1,
                (int) $options['quality'],
                (int) $options['max_size']
            )
        );
        ?>
            <div class="wps-status" data-state="<?php echo esc_attr( $status['state'] ); ?>">
                <span class="wps-status__dot" aria-hidden="true"></span>
                <span class="wps-status__label"><?php esc_html_e( 'Sin trabajo en curso', 'webp-studio' ); ?></span>
            </div>
            <p class="wps-status__message" aria-live="polite"></p>

            <div class="wps-job" data-job="convert" hidden>
                <div class="wps-job__track"><div class="wps-job__fill"></div></div>
                <p class="wps-job__text"></p>
            </div>

            <div class="wps-actions">
                <button type="button" class="wps-btn wps-btn--primary" data-action="convert" <?php disabled( 0, $pending ); ?>>
                    <?php
                    echo esc_html(
                        $pending > 0
                            ? sprintf(
                                /* translators: %d: pending count. */
                                _n( 'Convertir %d imagen', 'Convertir %d imágenes', $pending, 'webp-studio' ),
                                $pending
                            )
                            : __( 'Biblioteca convertida', 'webp-studio' )
                    );
                    ?>
                </button>
            </div>
            <p class="wps-feedback" data-feedback="convert" role="status"></p>

            <details class="wps-details">
                <summary><?php esc_html_e( 'Última ejecución', 'webp-studio' ); ?></summary>
                <table class="widefat striped">
                    <tbody>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Convertidas', 'webp-studio' ); ?></th>
                            <td data-run="processed"><?php echo esc_html( $status['processed'] ); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Omitidas', 'webp-studio' ); ?></th>
                            <td data-run="skipped"><?php echo esc_html( $status['skipped'] ); ?></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Última actualización', 'webp-studio' ); ?></th>
                            <td data-run="updated"><?php echo esc_html( $status['updated'] ? $status['updated'] : __( 'Nunca', 'webp-studio' ) ); ?></td>
                        </tr>
                    </tbody>
                </table>
            </details>
        </li>
        <?php
    }

    /**
     * Step 2: lighten heavy WebP.
     *
     * @param array $lighten Lightener progress.
     */
    private function render_step_lighten( array $lighten ) {
        $max = (int) $lighten['maxSize'];

        $this->step_open(
            'lighten',
            __( '2. Aligerar WebP pesados', 'webp-studio' ),
            __( 'Vuelve a comprimir los WebP que pesan de más. No cambia sus URLs y guarda una copia de cada imagen principal.', 'webp-studio' )
        );
        ?>
            <p class="wps-step__settings">
                <?php
                echo esc_html(
                    $max > 0
                        ? sprintf(
                            /* translators: 1: quality, 2: max size in px. */
                            __( 'Se usará calidad %1$d y un tamaño máximo de %2$d px.', 'webp-studio' ),
                            (int) $lighten['quality'],
                            $max
                        )
                        : sprintf(
                            /* translators: %d: quality. */
                            __( 'Se usará calidad %d y sin límite de tamaño.', 'webp-studio' ),
                            (int) $lighten['quality']
                        )
                );
                if ( 0 === $max ) {
                    echo ' ';
                    esc_html_e( 'Si quieres reducir también las dimensiones, define el Tamaño máximo en Ajustes.', 'webp-studio' );
                }
                ?>
            </p>

            <div class="wps-job" data-job="lighten">
                <div class="wps-job__track"><div class="wps-job__fill"></div></div>
                <p class="wps-job__text" data-lighten="text" aria-live="polite"></p>
            </div>

            <div class="wps-actions">
                <button type="button" class="wps-btn wps-btn--primary" data-lighten-action="start">
                    <?php esc_html_e( 'Revisar y aligerar', 'webp-studio' ); ?>
                </button>
                <button type="button" class="wps-btn" data-lighten-action="stop" hidden>
                    <?php esc_html_e( 'Detener', 'webp-studio' ); ?>
                </button>
            </div>
            <p class="wps-feedback" data-feedback="lighten" role="status"></p>

            <details class="wps-details" data-lighten="undo-box">
                <summary><?php esc_html_e( 'Deshacer', 'webp-studio' ); ?></summary>
                <p class="wps-card__hint"><?php esc_html_e( 'Devuelve cada imagen principal a como estaba antes de aligerarla, usando su copia.', 'webp-studio' ); ?></p>
                <div class="wps-actions">
                    <button type="button" class="wps-btn" data-lighten-action="restore"></button>
                </div>
            </details>
        </li>
        <?php
    }

    /**
     * Step 3: update links.
     *
     * @param array $state Queue progress.
     */
    private function render_step_links( array $state ) {
        $counts  = $state['counts'];
        $pending = (int) $counts['pending'];
        $handled = (int) $counts['done'] + (int) $counts['skipped'] + (int) $counts['failed'];
        $total   = $handled + $pending;
        $percent = $total > 0 ? (int) round( ( $handled / $total ) * 100 ) : 0;
        $ready   = ! empty( $state['tablesReady'] );

        $this->step_open(
            'links',
            __( '3. Actualizar enlaces', 'webp-studio' ),
            __( 'Cambia dentro del contenido las direcciones .jpg y .png por su .webp. Cada cambio se puede deshacer.', 'webp-studio' ),
            'data-queue="card"'
        );
        ?>
            <div class="wps-notice wps-notice--warning" data-queue="tables-notice" <?php echo $ready ? 'hidden' : ''; ?>>
                <p><?php esc_html_e( 'Faltan las tablas donde se guarda este trabajo.', 'webp-studio' ); ?></p>
                <div class="wps-actions">
                    <button type="button" class="wps-btn wps-btn--primary" data-queue-action="install">
                        <?php esc_html_e( 'Crear tablas', 'webp-studio' ); ?>
                    </button>
                </div>
            </div>

            <div class="wps-grid wps-grid--metrics">
                <?php
                $this->metric( __( 'Por actualizar', 'webp-studio' ), $pending, 'data-queue="pending"', 'wps-metric--pending' );
                $this->metric( __( 'Actualizadas', 'webp-studio' ), (int) $counts['done'], 'data-queue="done"', 'wps-metric--done' );
                $this->metric( __( 'URLs cambiadas', 'webp-studio' ), (int) $state['replacements'], 'data-queue="replacements"' );
                ?>
            </div>

            <div class="wps-job" data-queue="job" <?php echo $total > 0 ? '' : 'hidden'; ?>>
                <div class="wps-job__track"><div class="wps-job__fill" data-queue="fill" style="width:<?php echo esc_attr( $percent ); ?>%"></div></div>
                <p class="wps-job__text" data-queue="progress">
                    <?php
                    printf(
                        /* translators: 1: handled entries, 2: total entries. */
                        esc_html__( 'Revisadas %1$d de %2$d entradas.', 'webp-studio' ),
                        (int) $handled,
                        (int) $total
                    );
                    ?>
                </p>
            </div>

            <div class="wps-actions">
                <button type="button" class="wps-btn <?php echo $pending > 0 ? '' : 'wps-btn--primary'; ?>" data-queue-action="enqueue">
                    <?php esc_html_e( 'Buscar enlaces antiguos', 'webp-studio' ); ?>
                </button>
                <button type="button" class="wps-btn <?php echo $pending > 0 ? 'wps-btn--primary' : ''; ?>" data-queue-action="process" <?php disabled( 0, $pending ); ?>>
                    <?php
                    echo esc_html(
                        $pending > 0
                            ? sprintf(
                                /* translators: %d: entries to update. */
                                _n( 'Actualizar %d entrada', 'Actualizar %d entradas', $pending, 'webp-studio' ),
                                $pending
                            )
                            : __( 'Actualizar entradas', 'webp-studio' )
                    );
                    ?>
                </button>
            </div>
            <p class="wps-feedback" data-feedback="links" role="status"></p>

            <details class="wps-details">
                <summary><?php esc_html_e( 'Opciones avanzadas', 'webp-studio' ); ?></summary>

                <label class="wps-check">
                    <input type="checkbox" data-queue-option="dry_run" />
                    <?php esc_html_e( 'Simular: contar sin cambiar nada', 'webp-studio' ); ?>
                </label>
                <label class="wps-check">
                    <input type="checkbox" data-queue-option="restart" />
                    <?php esc_html_e( 'Empezar la búsqueda desde cero', 'webp-studio' ); ?>
                </label>
                <label class="wps-check">
                    <input type="checkbox" data-queue-option="include_revisions" />
                    <?php esc_html_e( 'Incluir revisiones', 'webp-studio' ); ?>
                </label>

                <p class="wps-card__hint" data-queue="summary">
                    <?php
                    printf(
                        /* translators: 1: skipped count, 2: failed count, 3: scan phase. */
                        esc_html__( '%1$d omitidas, %2$d con error. Búsqueda: %3$s.', 'webp-studio' ),
                        (int) $counts['skipped'],
                        (int) $counts['failed'],
                        esc_html( $this->queue_phase_label( $state ) )
                    );
                    ?>
                </p>

                <table class="widefat striped" data-queue="reasons" <?php echo empty( $state['reasons'] ) ? 'hidden' : ''; ?>>
                    <tbody>
                        <?php foreach ( $state['reasons'] as $reason ) : ?>
                            <tr>
                                <th scope="row"><?php echo esc_html( $this->queue_reason_label( $reason['reason'] ) ); ?></th>
                                <td><?php echo esc_html( number_format_i18n( $reason['count'] ) ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>

                <p class="wps-card__hint" data-queue="last" <?php echo $state['last'] ? '' : 'hidden'; ?>>
                    <?php
                    if ( $state['last'] ) {
                        printf(
                            /* translators: 1: entry id, 2: replacements count, 3: date. */
                            esc_html__( 'Último cambio: entrada #%1$d, %2$d URLs, %3$s.', 'webp-studio' ),
                            (int) $state['last']['queueId'],
                            (int) $state['last']['replacements'],
                            esc_html( $state['last']['createdAt'] )
                        );
                    }
                    ?>
                </p>
                <div class="wps-actions">
                    <button type="button" class="wps-btn" data-queue-action="rollback" <?php disabled( 0, (int) $state['logOpen'] ); ?>>
                        <?php esc_html_e( 'Deshacer el último cambio', 'webp-studio' ); ?>
                    </button>
                </div>
            </details>
        </li>
        <?php
    }

    /**
     * Step 4: free space. The only irreversible one.
     *
     * @param array $state   Queue progress.
     * @param array $lighten Lightener progress.
     * @param array $options Saved options.
     */
    private function render_step_free( array $state, array $lighten, array $options ) {
        $purge   = $state['purge'];
        $key     = $this->purge_blocker_key( $purge );
        $texts   = $this->purge_blocker_strings();
        $blocked = '';

        if ( '' !== $key ) {
            $blocked = isset( $texts[ $key ] ) ? $texts[ $key ] : $texts['other'];
            $blocked = false !== strpos( $blocked, '%s' )
                ? sprintf( $blocked, $key )
                : sprintf( $blocked, (int) $purge['openRewrite'] );
        }

        $this->step_open(
            'free',
            __( '4. Liberar espacio', 'webp-studio' ),
            __( 'Borra archivos que ya no se usan.', 'webp-studio' )
        );
        ?>
            <section class="wps-subsection" aria-labelledby="wps-originals-title">
                <h3 id="wps-originals-title"><?php esc_html_e( 'Originales sin uso', 'webp-studio' ); ?></h3>
                <p class="wps-card__hint">
                    <?php esc_html_e( 'Un original solo se borra cuando se comprueba que ningún contenido lo usa, ni siquiera en miniatura.', 'webp-studio' ); ?>
                </p>

                <div class="wps-grid wps-grid--metrics">
                    <?php
                    $this->metric( __( 'Por borrar', 'webp-studio' ), (int) $purge['pending'], 'data-queue="purge-pending"', 'wps-metric--pending' );
                    $this->metric( __( 'En espera', 'webp-studio' ), (int) $purge['waiting'], 'data-queue="purge-waiting"' );
                    $this->metric( __( 'Borrados', 'webp-studio' ), isset( $state['purgeLogTotal'] ) ? (int) $state['purgeLogTotal'] : 0, 'data-queue="purge-deleted"' );
                    ?>
                </div>

                <p class="wps-card__hint">
                    <?php
                    echo esc_html(
                        empty( $options['delete_original'] )
                            ? __( 'El borrado automático está desactivado: solo se borra si pulsas este botón.', 'webp-studio' )
                            : __( 'También se borran solos en segundo plano cuando se comprueba que nadie los usa.', 'webp-studio' )
                    );
                    ?>
                    <?php esc_html_e( 'En espera: siguen en uso, comparten archivo o les falta el WebP.', 'webp-studio' ); ?>
                </p>

                <div class="wps-notice wps-notice--warning" data-queue="purge-blocked" <?php echo '' !== $key ? '' : 'hidden'; ?>>
                    <p data-queue="purge-blocked-text"><?php echo esc_html( $blocked ); ?></p>
                </div>

                <p class="wps-card__hint" data-queue="refs-at">
                    <?php
                    if ( ! empty( $state['refs']['at'] ) ) {
                        echo esc_html( sprintf( $this->strings()['refsAt'], $state['refs']['at'] ) );
                    } else {
                        echo esc_html( $this->strings()['refsNone'] );
                    }
                    ?>
                </p>

                <div class="wps-actions">
                    <button type="button" class="wps-btn wps-btn--danger" data-queue-action="purge-originals" <?php disabled( 0, (int) $purge['pending'] ); ?>>
                        <?php esc_html_e( 'Comprobar y borrar originales', 'webp-studio' ); ?>
                    </button>
                    <button type="button" class="wps-btn" data-queue-action="purge-simulate" <?php disabled( 0, (int) $purge['pending'] ); ?>>
                        <?php esc_html_e( 'Simular', 'webp-studio' ); ?>
                    </button>
                </div>
                <p class="wps-feedback" data-feedback="originals" role="status"></p>
            </section>

            <section class="wps-subsection" aria-labelledby="wps-backups-title">
                <h3 id="wps-backups-title"><?php esc_html_e( 'Copias de aligerado', 'webp-studio' ); ?></h3>
                <p class="wps-card__hint" data-lighten="backups"></p>
                <p class="wps-card__hint">
                    <?php esc_html_e( 'Al borrarlas ya no podrás deshacer el aligerado, y pueden ser la única versión en calidad completa.', 'webp-studio' ); ?>
                </p>
                <div class="wps-actions">
                    <button type="button" class="wps-btn wps-btn--danger" data-lighten-action="purge">
                        <?php esc_html_e( 'Borrar copias', 'webp-studio' ); ?>
                    </button>
                </div>
                <p class="wps-feedback" data-feedback="backups" role="status"></p>
            </section>

            <details class="wps-details">
                <summary><?php esc_html_e( 'Historial de enlaces', 'webp-studio' ); ?></summary>
                <p class="wps-card__hint">
                    <?php esc_html_e( 'Guarda el valor anterior de cada enlace cambiado para poder deshacerlo. Si lo purgas, las imágenes siguen en WebP pero los enlaces ya no podrán volver atrás.', 'webp-studio' ); ?>
                </p>
                <div class="wps-actions">
                    <button type="button" class="wps-btn wps-btn--danger" data-queue-action="purge-step-1" <?php disabled( 0, (int) $state['logTotal'] ); ?>>
                        <?php esc_html_e( 'Purgar historial', 'webp-studio' ); ?>
                    </button>
                </div>

                <div class="wps-notice wps-notice--warning" data-queue="purge" hidden>
                    <p><?php esc_html_e( 'Se perderá la posibilidad de deshacer los cambios de enlaces. No se puede deshacer.', 'webp-studio' ); ?></p>
                    <div class="wps-actions">
                        <button type="button" class="wps-btn wps-btn--danger" data-queue-action="purge-step-2">
                            <?php esc_html_e( 'Sí, purgar el historial', 'webp-studio' ); ?>
                        </button>
                        <button type="button" class="wps-btn" data-queue-action="purge-cancel">
                            <?php esc_html_e( 'Cancelar', 'webp-studio' ); ?>
                        </button>
                    </div>
                </div>
                <p class="wps-feedback" data-feedback="history" role="status"></p>
            </details>
        </li>
        <?php
    }

    /**
     * Actividad: one card.
     *
     * @param array $status Status payload.
     */
    private function render_activity_panel( array $status ) {
        $options = $this->plugin->get_options();
        $history = $this->plugin->get_history_entries( 10 );
        $total   = count( $this->plugin->get_history_entries( PHP_INT_MAX ) );
        ?>
        <div class="wps-card">
            <h2><?php esc_html_e( 'Registro de actividad', 'webp-studio' ); ?></h2>

            <label class="wps-check">
                <input type="checkbox" data-action="toggle-activity" aria-describedby="wps-activity-hint"
                    <?php checked( ! empty( $options['activity_log'] ) ); ?> />
                <?php esc_html_e( 'Registrar también las conversiones correctas', 'webp-studio' ); ?>
            </label>
            <p class="wps-field__hint" id="wps-activity-hint">
                <?php esc_html_e( 'Los avisos y errores se registran siempre.', 'webp-studio' ); ?>
            </p>
            <p class="wps-feedback" data-feedback="activity" role="status"></p>

            <ul class="wps-log">
                <?php if ( empty( $history ) ) : ?>
                    <li class="wps-log__empty"><?php esc_html_e( 'Todavía no hay actividad registrada.', 'webp-studio' ); ?></li>
                <?php endif; ?>
                <?php foreach ( $history as $entry ) : ?>
                    <li class="wps-log__entry" data-level="<?php echo esc_attr( $entry['level'] ); ?>">
                        <span class="wps-log__meta"><?php echo esc_html( $entry['time'] ); ?></span>
                        <?php echo esc_html( $entry['message'] ); ?>
                    </li>
                <?php endforeach; ?>
            </ul>

            <div class="wps-actions">
                <button type="button" class="wps-btn" data-action="more-log" data-page="1" <?php echo $total > 10 ? '' : 'hidden'; ?>>
                    <?php esc_html_e( 'Ver más', 'webp-studio' ); ?>
                </button>
                <button type="button" class="wps-btn wps-btn--danger" data-action="clear-log">
                    <?php esc_html_e( 'Vaciar registro', 'webp-studio' ); ?>
                </button>
            </div>

            <div data-role="skips" <?php echo empty( $status['skips'] ) ? 'hidden' : ''; ?>>
                <h3><?php esc_html_e( 'Motivos de omisión', 'webp-studio' ); ?></h3>
                <ul class="wps-skips">
                    <?php foreach ( (array) $status['skips'] as $reason ) : ?>
                        <li>
                            <?php
                            printf(
                                /* translators: 1: count, 2: reason description. */
                                esc_html__( '%1$d — %2$s', 'webp-studio' ),
                                (int) $reason['count'],
                                esc_html( $reason['message'] )
                            );
                            ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
        <?php
    }

    /**
     * Spanish label for a scan phase key.
     *
     * @param array $state Progress payload.
     * @return string
     */
    private function queue_phase_label( array $state ) {
        $labels = array(
            'post'     => __( 'entradas', 'webp-studio' ),
            'postmeta' => __( 'campos personalizados', 'webp-studio' ),
            'option'   => __( 'opciones', 'webp-studio' ),
            'refs'     => __( 'referencias', 'webp-studio' ),
            'done'     => __( 'terminado', 'webp-studio' ),
        );

        $phase = isset( $state['phase'] ) ? (string) $state['phase'] : 'done';

        return isset( $labels[ $phase ] ) ? $labels[ $phase ] : $phase;
    }

    /**
     * Spanish label for a machine-readable skip or failure reason.
     *
     * Every reason the queue can record is named here. An unnamed reason would
     * render as its raw key, which tells the reader nothing.
     *
     * @param string $reason Reason key.
     * @return string
     */
    private function queue_reason_label( $reason ) {
        $labels = $this->queue_reason_labels();
        $reason = (string) $reason;

        return isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason;
    }

    /**
     * All reason labels, also handed to the script so it can redraw the table.
     *
     * @return array
     */
    private function queue_reason_labels() {
        return array(
            'rewritten'         => __( 'Actualizadas correctamente', 'webp-studio' ),
            'no_local_attachment' => __( 'Sin adjunto local (imagen de otro dominio)', 'webp-studio' ),
            'no_webp_file'      => __( 'El archivo WebP todavía no existe', 'webp-studio' ),
            'unserializable'    => __( 'Valor serializado que no se puede leer', 'webp-studio' ),
            'duplicate_meta'    => __( 'El campo está repetido en el mismo post', 'webp-studio' ),
            'no_paths'          => __( 'Sin rutas de imagen', 'webp-studio' ),
            'no_change'         => __( 'Nada que cambiar', 'webp-studio' ),
            'empty'             => __( 'Valor vacío', 'webp-studio' ),
            'missing'           => __( 'El contenido ya no existe', 'webp-studio' ),
            'rolled_back'       => __( 'Deshechas manualmente', 'webp-studio' ),
            'log_failed'        => __( 'No se pudo guardar el valor anterior', 'webp-studio' ),
            'write_failed'      => __( 'No se pudo escribir el nuevo valor', 'webp-studio' ),
            'content_changed'   => __( 'El contenido cambió mientras se actualizaba', 'webp-studio' ),
            'ambiguous_owner'   => __( 'Varios adjuntos reclaman el mismo archivo', 'webp-studio' ),
        );
    }
}
