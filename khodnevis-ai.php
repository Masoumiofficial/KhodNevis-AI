<?php
/**
 * Plugin Name:       خودنویس هوشمند (KhodNevis AI)
 * Plugin URI:        https://ahangban.ir/
 * Description:       سیستم هوشمند تولید، سئو و انتشار خودکار مقالات (اخبار، آموزش، معرفی آثار) بر اساس تقویم محتوایی با هوش مصنوعی.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            KhodNevis AI
 * Text Domain:       khodnevis-ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package KhodNevis_AI
 */

// جلوگیری از دسترسی مستقیم به فایل.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * کلاس اصلی افزونه «خودنویس هوشمند (KhodNevis AI)».
 *
 * تمام آپشن‌ها، هوک‌ها و متغیرها با پیشوند knai_ ثبت می‌شوند.
 */
final class KhodNevis_AI {

	const VERSION          = '1.0.0';
	const OPTION_SETTINGS  = 'knai_settings';
	const OPTION_USED      = 'knai_used_topics';
	const OPTION_LOGS      = 'knai_logs';
	const CRON_HOOK        = 'knai_cron_event';
	const PAGE_SLUG        = 'khodnevis-ai';

	/**
	 * نمونه Singleton کلاس.
	 *
	 * @var KhodNevis_AI|null
	 */
	private static $instance = null;

	/**
	 * دریافت نمونه Singleton.
	 *
	 * @return KhodNevis_AI
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * سازنده: ثبت هوک‌های افزونه.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );

		// عملیات دستی از طریق admin-post.php (با Nonce و بررسی دسترسی).
		add_action( 'admin_post_knai_manual_run', array( $this, 'handle_manual_run' ) );
		add_action( 'admin_post_knai_clear_topics', array( $this, 'handle_clear_topics' ) );

		// اجرای زمان‌بندی‌شده WP-Cron.
		add_action( self::CRON_HOOK, array( $this, 'cron_run' ) );

		// باززمان‌بندی Cron هنگام ذخیره تنظیمات.
		add_action( 'update_option_' . self::OPTION_SETTINGS, array( $this, 'reschedule_cron' ) );

		// لینک تنظیمات در فهرست افزونه‌ها.
		add_filter(
			'plugin_action_links_' . plugin_basename( __FILE__ ),
			array( $this, 'action_links' )
		);
	}

	/**
	 * مقادیر پیش‌فرض تنظیمات.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'api_endpoint'     => 'https://api.openai.com/v1/chat/completions',
			'api_key'          => '',
			'model'            => 'gpt-4o',
			'site_identity'    => 'رسانه موسیقی آهنگ‌بان (ahangban.ir)؛ مرجع اخبار موسیقی، آموزش ساز و معرفی آثار هنری',
			'post_status'      => 'draft',
			'cron_interval'    => 'daily',
			'default_category' => 0,
			'calendar'         => '',
		);
	}

	/**
	 * دریافت تنظیمات افزونه (همراه با ادغام مقادیر پیش‌فرض).
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPTION_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::get_defaults(), $saved );
	}

	/**
	 * دریافت تاریخچه موضوعات مصرف‌شده.
	 *
	 * @return string[]
	 */
	public static function get_used_topics() {
		$used = get_option( self::OPTION_USED, array() );
		return is_array( $used ) ? $used : array();
	}

	/**
	 * دریافت لاگ رویدادها (حداکثر ۲۰ مورد).
	 *
	 * @return array
	 */
	public static function get_logs() {
		$logs = get_option( self::OPTION_LOGS, array() );
		return is_array( $logs ) ? $logs : array();
	}

	/* ---------------------------------------------------------------------
	 * چرخه عمر افزونه (فعال‌سازی / غیرفعال‌سازی)
	 * ------------------------------------------------------------------ */

	/**
	 * هنگام فعال‌سازی افزونه.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( false === get_option( self::OPTION_SETTINGS, false ) ) {
			update_option( self::OPTION_SETTINGS, self::get_defaults() );
		}
		if ( false === get_option( self::OPTION_USED, false ) ) {
			update_option( self::OPTION_USED, array() );
		}
		if ( false === get_option( self::OPTION_LOGS, false ) ) {
			update_option( self::OPTION_LOGS, array() );
		}

		self::instance()->reschedule_cron();
	}

	/**
	 * هنگام غیرفعال‌سازی افزونه: پاک‌سازی زمان‌بندی WP-Cron.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * ثبت/بازثبت زمان‌بندی Cron بر اساس بازه انتخابی کاربر.
	 *
	 * @return void
	 */
	public function reschedule_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK );

		$settings = self::get_settings();
		$interval = $settings['cron_interval'];

		if ( ! in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
			$interval = 'daily';
		}

		wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), $interval, self::CRON_HOOK );
	}

	/**
	 * اطمینان از فعال بودن زمان‌بندی (تعمیر خودکار).
	 *
	 * @return void
	 */
	private function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$settings = self::get_settings();
			$interval = $settings['cron_interval'];

			if ( ! in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
				$interval = 'daily';
			}
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), $interval, self::CRON_HOOK );
		}
	}

	/* ---------------------------------------------------------------------
	 * پیشخوان (منو، تنظیمات، صفحه)
	 * ------------------------------------------------------------------ */

	/**
	 * ثبت منوی مستقل در پیشخوان.
	 *
	 * @return void
	 */
	public function admin_menu() {
		add_menu_page(
			'خودنویس هوشمند (KhodNevis AI)',
			'خودنویس هوشمند',
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' ),
			'dashicons-welcome-write-blog',
			80
		);
	}

	/**
	 * لینک تنظیمات در فهرست افزونه‌ها.
	 *
	 * @param string[] $links لینک‌های موجود.
	 * @return string[]
	 */
	public function action_links( $links ) {
		$url   = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$mine  = '<a href="' . esc_url( $url ) . '">' . esc_html( 'تنظیمات' ) . '</a>';
		array_unshift( $links, $mine );
		return $links;
	}

	/**
	 * ثبت تنظیمات با Settings API.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'knai_settings_group',
			self::OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => self::get_defaults(),
			)
		);
	}

	/**
	 * پاک‌سازی و اعتبارسنجی تمام ورودی‌های تنظیمات.
	 *
	 * @param mixed $input ورودی خام از فرم.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$clean    = self::get_defaults();
		$defaults = self::get_defaults();

		if ( ! is_array( $input ) ) {
			return $clean;
		}

		// ۱) آدرس وب‌سرویس.
		if ( isset( $input['api_endpoint'] ) ) {
			$endpoint = esc_url_raw( trim( wp_unslash( $input['api_endpoint'] ) ) );
			$clean['api_endpoint'] = ( '' !== $endpoint ) ? $endpoint : $defaults['api_endpoint'];
		}

		// ۲) کلید API.
		if ( isset( $input['api_key'] ) ) {
			$clean['api_key'] = sanitize_text_field( wp_unslash( $input['api_key'] ) );
		}

		// ۳) نام مدل.
		if ( isset( $input['model'] ) ) {
			$model = sanitize_text_field( wp_unslash( $input['model'] ) );
			$clean['model'] = ( '' !== $model ) ? $model : $defaults['model'];
		}

		// ۴) هویت و حوزه سایت.
		if ( isset( $input['site_identity'] ) ) {
			$identity = sanitize_textarea_field( wp_unslash( $input['site_identity'] ) );
			$clean['site_identity'] = ( '' !== $identity ) ? $identity : $defaults['site_identity'];
		}

		// ۵) وضعیت انتشار.
		$status = isset( $input['post_status'] ) ? sanitize_key( wp_unslash( $input['post_status'] ) ) : 'draft';
		$clean['post_status'] = in_array( $status, array( 'draft', 'publish' ), true ) ? $status : 'draft';

		// ۶) بازه زمانی اجرای خودکار.
		$interval = isset( $input['cron_interval'] ) ? sanitize_key( wp_unslash( $input['cron_interval'] ) ) : 'daily';
		$clean['cron_interval'] = in_array( $interval, array( 'daily', 'twicedaily', 'hourly' ), true ) ? $interval : 'daily';

		// ۷) دسته‌بندی پیش‌فرض.
		$category = isset( $input['default_category'] ) ? absint( $input['default_category'] ) : 0;
		if ( $category > 0 && ! term_exists( $category, 'category' ) ) {
			$category = 0;
		}
		if ( 0 === $category ) {
			$category = absint( get_option( 'default_category' ) );
		}
		$clean['default_category'] = $category;

		// ۸) تقویم محتوایی.
		if ( isset( $input['calendar'] ) ) {
			$clean['calendar'] = sanitize_textarea_field( wp_unslash( $input['calendar'] ) );
		}

		return $clean;
	}

	/**
	 * نمایش پیام‌های کوتاه پس از عملیات (notice).
	 *
	 * @return void
	 */
	public function admin_notices() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, self::PAGE_SLUG ) ) {
			return;
		}

		$msg = isset( $_GET['knai_msg'] ) ? sanitize_key( wp_unslash( $_GET['knai_msg'] ) ) : '';

		if ( 'ok' === $msg ) {
			$detail = isset( $_GET['knai_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['knai_detail'] ) ) : '';
			$link   = '';
			$post_id = isset( $_GET['knai_post'] ) ? absint( $_GET['knai_post'] ) : 0;

			if ( $post_id > 0 && get_post( $post_id ) ) {
				$edit_url = get_edit_post_link( $post_id, 'raw' );
				if ( $edit_url ) {
					$link = ' <a href="' . esc_url( $edit_url ) . '">' . esc_html( 'ویرایش نوشته' ) . '</a>';
				}
			}

			printf(
				'<div class="notice notice-success is-dismissible"><p>%s%s</p></div>',
				esc_html( '✅ ' . ( '' !== $detail ? $detail : 'یک مقاله با موفقیت تولید شد.' ) ),
				$link // خروجی از بالا escape شده است.
			);
			return;
		}

		if ( 'err' === $msg ) {
			$detail = isset( $_GET['knai_detail'] ) ? sanitize_text_field( wp_unslash( $_GET['knai_detail'] ) ) : 'خطای ناشناخته رخ داد.';
			printf(
				'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
				esc_html( '❌ ' . $detail )
			);
			return;
		}

		if ( 'cleared' === $msg ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( '🗑️ تاریخچه موضوعات مصرف‌شده پاک شد. از اولین ردیف تقویم محتوایی شروع خواهد شد.' ) . '</p></div>';
		}
	}

	/**
	 * رندرسازی صفحه تنظیمات افزونه (کاملاً فارسی و RTL).
	 *
	 * @return void
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'شما دسترسی لازم برای مشاهده این صفحه را ندارید.' ) );
		}

		$this->ensure_cron_scheduled();

		$settings = self::get_settings();
		$logs     = array_reverse( self::get_logs() );
		$used     = self::get_used_topics();

		// تعداد خطوط استفاده‌شده از تقویم.
		$calendar_lines = array_values( array_filter( array_map( 'trim', explode( "\n", (string) $settings['calendar'] ) ) ) );
		$used_count     = 0;
		foreach ( $calendar_lines as $line ) {
			if ( in_array( md5( $line ), $used, true ) ) {
				$used_count++;
			}
		}
		?>
		<div class="wrap knai-wrap" dir="rtl" style="direction:rtl;text-align:right;">
			<h1>
				<span class="dashicons dashicons-welcome-write-blog" style="font-size:30px;width:30px;height:30px;line-height:30px;margin-left:8px;vertical-align:middle;"></span>
				خودنویس هوشمند (KhodNevis AI)
				<span style="font-size:13px;font-weight:400;color:#777;">نسخه <?php echo esc_html( self::VERSION ); ?></span>
			</h1>

			<p class="description" style="max-width:820px;">
				سیستم هوشمند تولید، سئو و انتشار خودکار مقالات (اخبار، آموزش، معرفی آثار) بر اساس تقویم محتوایی با هوش مصنوعی.
				هر بار اجرا، اولین خط استفاده‌نشده از تقویم محتوایی برداشته شده و پس از انتشار موفق، هش آن در تاریخچه ثبت می‌شود.
			</p>

			<form method="post" action="options.php" style="max-width:860px;">
				<?php settings_fields( 'knai_settings_group' ); ?>

				<h2 style="margin-top:24px;border-bottom:1px solid #dcdcde;padding-bottom:6px;">⚙️ اتصال به وب‌سرویس هوش مصنوعی</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="knai_api_endpoint">آدرس وب‌سرویس (API Endpoint)</label></th>
						<td>
							<input type="url" class="regular-text ltr" id="knai_api_endpoint" dir="ltr"
								name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[api_endpoint]"
								value="<?php echo esc_attr( $settings['api_endpoint'] ); ?>" placeholder="https://api.openai.com/v1/chat/completions" />
							<p class="description">
								سازگار با استاندارد Chat Completions. مثال‌ها:
								<code dir="ltr">https://api.openai.com/v1/chat/completions</code>،
								<code dir="ltr">https://platform.arena.ai/docs</code>،
								<code dir="ltr">https://platform.arena.ai/docs/api</code>،
								<code dir="ltr">https://platform.arena.ai/</code>
								— تا با هر پلتفرم و API سازگار کار کند.
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="knai_api_key">کلید API</label></th>
						<td>
							<input type="password" class="regular-text ltr" id="knai_api_key" dir="ltr" autocomplete="new-password"
								name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[api_key]"
								value="<?php echo esc_attr( $settings['api_key'] ); ?>" placeholder="sk-..." />
							<p class="description">
								<?php
								if ( '' !== $settings['api_key'] ) {
									echo esc_html( '✅ کلید API ذخیره شده است (برای جایگزینی، مقدار جدید را وارد کنید).' );
								} else {
									echo esc_html( '⚠️ هنوز کلیدی ثبت نشده است؛ بدون آن امکان تولید مقاله وجود ندارد.' );
								}
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="knai_model">نام مدل هوش مصنوعی</label></th>
						<td>
							<input type="text" class="regular-text ltr" id="knai_model" dir="ltr"
								name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[model]"
								value="<?php echo esc_attr( $settings['model'] ); ?>" placeholder="gpt-4o" />
							<p class="description">مثال: <code dir="ltr">gpt-4o</code> یا <code dir="ltr">claude-sonnet-4-5</code></p>
						</td>
					</tr>
				</table>

				<h2 style="margin-top:24px;border-bottom:1px solid #dcdcde;padding-bottom:6px;">📝 هویت سایت و انتشار</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="knai_identity">هویت و حوزه سایت</label></th>
						<td>
							<textarea id="knai_identity" class="large-text" rows="3"
								name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[site_identity]"><?php echo esc_textarea( $settings['site_identity'] ); ?></textarea>
							<p class="description">این متن در پرامپت مدل قرار می‌گیرد تا متناسب با حوزه کاری سایت نوشته شود.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">وضعیت انتشار نوشته‌ها</th>
						<td>
							<label style="margin-left:18px;">
								<input type="radio" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[post_status]" value="draft"
									<?php checked( $settings['post_status'], 'draft' ); ?> />
								پیش‌نویس (draft) — پیش‌فرض
							</label>
							<label>
								<input type="radio" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[post_status]" value="publish"
									<?php checked( $settings['post_status'], 'publish' ); ?> />
								انتشار مستقیم (publish)
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="knai_interval">بازه زمانی اجرای خودکار</label></th>
						<td>
							<select id="knai_interval" name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[cron_interval]">
								<option value="daily" <?php selected( $settings['cron_interval'], 'daily' ); ?>>روزانه (daily)</option>
								<option value="twicedaily" <?php selected( $settings['cron_interval'], 'twicedaily' ); ?>>دو بار در روز (twicedaily)</option>
								<option value="hourly" <?php selected( $settings['cron_interval'], 'hourly' ); ?>>ساعتی (hourly)</option>
							</select>
							<p class="description">زمان‌بندی WP-Cron بلافاصله پس از ذخیره تنظیمات با این بازه بازتنظیم می‌شود.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="knai_category">دسته‌بندی پیش‌فرض نوشته‌ها</label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'taxonomy'     => 'category',
									'name'         => self::OPTION_SETTINGS . '[default_category]',
									'id'           => 'knai_category',
									'selected'     => $settings['default_category'],
									'show_option_none' => '— انتخاب دسته —',
									'option_none_value' => '0',
									'value_field'  => 'term_id',
									'hide_empty'   => false,
									'hierarchical' => true,
									'echo'         => true,
								)
							);
							?>
						</td>
					</tr>
				</table>

				<h2 style="margin-top:24px;border-bottom:1px solid #dcdcde;padding-bottom:6px;">🗓️ تقویم محتوایی</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="knai_calendar">ردیف‌های تقویم محتوایی</label></th>
						<td>
							<textarea id="knai_calendar" class="large-text code" rows="12" dir="rtl"
								name="<?php echo esc_attr( self::OPTION_SETTINGS ); ?>[calendar]"
								placeholder="<?php echo esc_attr( "خبر | جزئیات کنسرت جدید همایون شجریان | https://example.com/news" ); ?>"><?php echo esc_textarea( $settings['calendar'] ); ?></textarea>
							<p class="description">
								هر خط یک ردیف محتوا با فرمت زیر:<br />
								<code dir="rtl">نوع محتوا | موضوع یا کلیدواژه | لینک منبع خارجی (اختیاری)</code>
							</p>
							<div style="background:#f6f7f7;border-right:4px solid #2271b1;padding:10px 14px;margin-top:8px;line-height:2;">
								<strong>مثال راهنما:</strong><br />
								<code dir="rtl">خبر | جزئیات کنسرت جدید همایون شجریان | https://example.com/news</code><br />
								<code dir="rtl">آموزش | آموزش گیتار برای مبتدیان و آکوردهای پایه</code><br />
								<code dir="rtl">معرفی آثار | نقد و بررسی آلبوم جدید ...</code><br />
								<span class="description">اگر فقط موضوع را بدون علامت <code>|</code> بنویسید، نوع محتوا «مقاله جامع» در نظر گرفته می‌شود.</span>
							</div>
							<p class="description">
								وضعیت تقویم: <strong><?php echo esc_html( $used_count . ' از ' . count( $calendar_lines ) . ' ردیف مصرف شده' ); ?></strong>
								(هش md5 هر خط پس از انتشار موفق در آپشن <code>knai_used_topics</code> ذخیره می‌شود).
							</p>
						</td>
					</tr>
				</table>

				<?php submit_button( 'ذخیره تنظیمات' ); ?>
			</form>

			<h2 style="margin-top:30px;border-bottom:1px solid #dcdcde;padding-bottom:6px;">🚀 عملیات</h2>
			<div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="knai_manual_run" />
					<?php wp_nonce_field( 'knai_manual_run' ); ?>
					<?php submit_button( 'اجرای دستی خودنویس (تولید ۱ مقاله همین حالا)', 'primary', 'submit', false, array( 'style' => 'float:right;' ) ); ?>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="knai_clear_topics" />
					<?php wp_nonce_field( 'knai_clear_topics' ); ?>
					<?php submit_button( 'پاک‌سازی تاریخچه موضوعات مصرف‌شده', 'secondary', 'submit', false, array( 'style' => 'float:right;' ) ); ?>
				</form>
			</div>
			<div class="clear"></div>

			<h2 style="margin-top:30px;border-bottom:1px solid #dcdcde;padding-bottom:6px;">📜 تاریخچه رویدادها (۲۰ مورد آخر)</h2>
			<?php if ( empty( $logs ) ) : ?>
				<p class="description">هنوز رویدادی ثبت نشده است.</p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:960px;">
					<thead>
						<tr>
							<th style="width:30px;">#</th>
							<th style="width:160px;">تاریخ و ساعت</th>
							<th style="width:90px;">وضعیت</th>
							<th>پیام</th>
							<th style="width:110px;">لینک</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $logs as $index => $log ) : ?>
							<?php
								$is_success = ( isset( $log['status'] ) && 'success' === $log['status'] );
								$time       = isset( $log['time'] ) ? $log['time'] : '';
								$message    = isset( $log['message'] ) ? $log['message'] : '';
								$link       = isset( $log['link'] ) ? $log['link'] : '';
								$row_no     = count( $logs ) - $index;
							?>
							<tr>
								<td><?php echo esc_html( $row_no ); ?></td>
								<td dir="ltr" style="text-align:right;"><?php echo esc_html( $time ); ?></td>
								<td>
									<?php if ( $is_success ) : ?>
										<span style="color:#00844d;font-weight:bold;">✅ موفق</span>
									<?php else : ?>
										<span style="color:#d63638;font-weight:bold;">❌ خطا</span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $message ); ?></td>
								<td>
									<?php if ( '' !== $link ) : ?>
										<a class="button button-small" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="noopener">ویرایش</a>
									<?php else : ?>
										—
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * عملیات دستی (admin-post.php)
	 * ------------------------------------------------------------------ */

	/**
	 * هدایت پس از عملیات به صفحه تنظیمات.
	 *
	 * @param string $msg  کد پیام (ok|err|cleared).
	 * @param string $detail جزئیات پیام.
	 * @param int    $post_id شناسه نوشته ساخته‌شده (در صورت وجود).
	 * @return void
	 */
	private function redirect_to_settings( $msg, $detail = '', $post_id = 0 ) {
		$url = add_query_arg(
			array(
				'page'       => self::PAGE_SLUG,
				'knai_msg'   => sanitize_key( $msg ),
				'knai_detail'=> sanitize_text_field( $detail ),
			),
			admin_url( 'admin.php' )
		);

		if ( $post_id > 0 ) {
			$url = add_query_arg( 'knai_post', absint( $post_id ), $url );
		}

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * اجرای دستی تولید ۱ مقاله (با بررسی Nonce و دسترسی manage_options).
	 *
	 * @return void
	 */
	public function handle_manual_run() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'دسترسی غیرمجاز: manage_options لازم است.' ), 'خطای دسترسی', array( 'response' => 403 ) );
		}

		check_admin_referer( 'knai_manual_run' );

		$result = $this->run_generation();

		if ( is_wp_error( $result ) ) {
			$this->redirect_to_settings( 'err', $result->get_error_message() );
		}

		$this->redirect_to_settings(
			'ok',
			'یک مقاله با موفقیت تولید شد.',
			isset( $result['post_id'] ) ? absint( $result['post_id'] ) : 0
		);
	}

	/**
	 * پاک‌سازی تاریخچه موضوعات مصرف‌شده (ریست تقویم).
	 *
	 * @return void
	 */
	public function handle_clear_topics() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( 'دسترسی غیرمجاز: manage_options لازم است.' ), 'خطای دسترسی', array( 'response' => 403 ) );
		}

		check_admin_referer( 'knai_clear_topics' );

		update_option( self::OPTION_USED, array() );

		$this->redirect_to_settings( 'cleared', 'تاریخچه موضوعات پاک شد.' );
	}

	/* ---------------------------------------------------------------------
	 * اجرای زمان‌بندی‌شده (WP-Cron)
	 * ------------------------------------------------------------------ */

	/**
	 * اجرای خودکار تولید مقاله.
	 *
	 * @return void
	 */
	public function cron_run() {
		$this->run_generation(); // نتیجه در لاگ (knai_logs) ثبت می‌شود.
	}

	/* ---------------------------------------------------------------------
	 * موتور تولید محتوا
	 * ------------------------------------------------------------------ */

	/**
	 * اجرای کامل چرخه: انتخاب موضوع ← پرامپت ← فراخوانی API ← ثبت نوشته ← لاگ.
	 *
	 * @return array|WP_Error آرایه ['post_id'=>int] در موفقیت یا WP_Error.
	 */
	private function run_generation() {
		$settings = self::get_settings();

		// بررسی پیش‌نیازها.
		if ( '' === trim( (string) $settings['api_key'] ) ) {
			$error = new WP_Error( 'knai_no_key', 'کلید API تنظیم نشده است؛ ابتدا تنظیمات را کامل کنید.' );
			$this->add_log( 'error', $error->get_error_message() );
			return $error;
		}

		if ( '' === trim( (string) $settings['api_endpoint'] ) ) {
			$error = new WP_Error( 'knai_no_endpoint', 'آدرس وب‌سرویس (API Endpoint) خالی است.' );
			$this->add_log( 'error', $error->get_error_message() );
			return $error;
		}

		// ۱) انتخاب اولین خط استفاده‌نشده از تقویم محتوایی.
		$topic = $this->pick_topic_line( $settings );
		if ( is_wp_error( $topic ) ) {
			$this->add_log( 'error', $topic->get_error_message() );
			return $topic;
		}

		// ۲) دریافت ۴۰ نوشته آخر برای لینک‌سازی داخلی واقعی.
		$recent_posts = $this->get_recent_posts_list();

		// ۳) ساخت پرامپت بر اساس نوع محتوا.
		$messages = $this->build_messages( $topic, $recent_posts, $settings );

		// ۴) فراخوانی وب‌سرویس.
		$raw = $this->call_api( $settings, $messages );
		if ( is_wp_error( $raw ) ) {
			$this->add_log( 'error', $raw->get_error_message() );
			return $raw;
		}

		// ۵) استخراج JSON معتبر از پاسخ.
		$data = $this->extract_json( $raw );
		if ( null === $data ) {
			$error = new WP_Error( 'knai_bad_json', 'پاسخ مدل قابل تفسیر به‌صورت JSON معتبر نبود.' );
			$this->add_log( 'error', $error->get_error_message() );
			return $error;
		}

		if ( empty( $data['title'] ) || empty( $data['content_html'] ) ) {
			$error = new WP_Error( 'knai_missing_keys', 'خروجی مدل فاقد کلیدهای الزامی title یا content_html است.' );
			$this->add_log( 'error', $error->get_error_message() );
			return $error;
		}

		// ۶) ایجاد نوشته در وردپرس + متادیتای سئو.
		$post_id = $this->create_post( $data, $settings, $topic );
		if ( is_wp_error( $post_id ) ) {
			$this->add_log( 'error', $post_id->get_error_message() );
			return $post_id;
		}

		// ۷) ثبت هش خط مصرف‌شده پس از انتشار موفق.
		$used        = self::get_used_topics();
		$used[]      = md5( $topic['line'] );
		$used        = array_values( array_unique( $used ) );
		update_option( self::OPTION_USED, $used );

		// ۸) لاگ موفقیت (لینک ویرایش به‌صورت دستی ساخته می‌شود تا در اجرای cron هم معتبر باشد).
		$edit_link = admin_url( 'post.php?post=' . absint( $post_id ) . '&action=edit' );
		$this->add_log(
			'success',
			sprintf(
				'تولید موفق «%s» (%s) — %s',
				wp_strip_all_tags( $data['title'] ),
				$topic['type'],
				'draft' === $settings['post_status'] ? 'پیش‌نویس ذخیره شد' : 'منتشر شد'
			),
			$edit_link ? $edit_link : ''
		);

		return array( 'post_id' => $post_id );
	}

	/**
	 * انتخاب اولین خط استفاده‌نشده از تقویم محتوایی و تحلیل آن.
	 *
	 * @param array $settings تنظیمات افزونه.
	 * @return array|WP_Error شامل line، type، topic و source.
	 */
	private function pick_topic_line( $settings ) {
		$lines = array_values(
			array_filter(
				array_map( 'trim', explode( "\n", (string) $settings['calendar'] ) ),
				static function ( $line ) {
					return '' !== $line;
				}
			)
		);

		if ( empty( $lines ) ) {
			return new WP_Error( 'knai_empty_calendar', 'تقویم محتوایی خالی است؛ ابتدا ردیف‌های محتوا را وارد کنید.' );
		}

		$used = self::get_used_topics();

		$selected = null;
		foreach ( $lines as $line ) {
			if ( ! in_array( md5( $line ), $used, true ) ) {
				$selected = $line;
				break;
			}
		}

		if ( null === $selected ) {
			return new WP_Error(
				'knai_calendar_exhausted',
				'همه ردیف‌های تقویم محتوایی استفاده شده‌اند؛ تاریخچه را پاک کنید یا ردیف‌های جدید اضافه نمایید.'
			);
		}

		// تحلیل فرمت: نوع | موضوع | لینک منبع.
		$parts = explode( '|', $selected );

		if ( count( $parts ) < 2 || '' === trim( (string) $parts[1] ) ) {
			// بدون علامت | یا بدون موضوع: نوع محتوا «مقاله جامع» و کل خط، موضوع است.
			$type   = 'مقاله جامع';
			$topic  = trim( $selected );
			$source = '';
		} else {
			$type   = trim( (string) $parts[0] );
			$topic  = trim( (string) $parts[1] );
			$source = isset( $parts[2] ) ? trim( implode( '|', array_slice( $parts, 2 ) ) ) : '';

			if ( '' === $type ) {
				$type = 'مقاله جامع';
			}
		}

		// نرمال‌سازی نوع محتوا.
		$type_key = $this->normalize_content_type( $type );

		return array(
			'line'   => $selected,
			'type'   => $type_key,
			'topic'  => $topic,
			'source' => $source,
		);
	}

	/**
	 * نرمال‌سازی نوع محتوا به چهار دسته استاندارد.
	 *
	 * @param string $type نوع واردشده توسط کاربر.
	 * @return string
	 */
	private function normalize_content_type( $type ) {
		$type = (string) $type;

		if ( false !== mb_strpos( $type, 'خبر' ) || false !== mb_strpos( $type, 'اخبار' ) ) {
			return 'خبر';
		}
		if ( false !== mb_strpos( $type, 'آموزش' ) || false !== mb_strpos( $type, 'آموز' ) ) {
			return 'آموزش';
		}
		if ( false !== mb_strpos( $type, 'معرفی' ) || false !== mb_strpos( $type, 'نقد' ) || false !== mb_strpos( $type, 'بررسی' ) ) {
			return 'معرفی آثار';
		}

		return 'مقاله جامع';
	}

	/**
	 * دریافت فهرست ۴۰ نوشته آخر منتشرشده (عنوان + لینک واقعی).
	 *
	 * @return string[] خطوط فهرست برای درج در پرامپت.
	 */
	private function get_recent_posts_list() {
		$posts = get_posts(
			array(
				'numberposts' => 40,
				'post_status' => 'publish',
				'post_type'   => 'post',
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);

		$list = array();
		foreach ( $posts as $post ) {
			$title = wp_strip_all_tags( get_the_title( $post ) );
			$url   = get_permalink( $post );
			if ( '' !== $title && $url ) {
				$list[] = '- ' . $title . ' | ' . $url;
			}
		}

		return $list;
	}

	/**
	 * ساخت پیام‌های پرامپت (سیستم + کاربر) بر اساس نوع محتوا.
	 *
	 * @param array $topic        اطلاعات موضوع انتخابی.
	 * @param array $recent_posts فهرست مقالات سایت.
	 * @param array $settings     تنظیمات افزونه.
	 * @return array
	 */
	private function build_messages( $topic, $recent_posts, $settings ) {
		$identity = (string) $settings['site_identity'];
		$type     = $topic['type'];

		// دستورالعمل اختصاصی هر نوع محتوا.
		$type_rules = '';
		if ( 'خبر' === $type ) {
			$type_rules = '
قوانین نوع محتوا «خبر»:
- لید خبری قوی در ۲ تا ۳ جمله اول (چهارچوب 5W1H: چه کسی، چه چیزی، کجا، چه زمانی، چرا، چگونه).
- لحن ژورنالیستی، رسمی، شفاف و بی‌طرفانه.
- پایبندی دقیق به اطلاعات موجود در لینک منبع؛ در صورت وجود منبع، هیچ ادعای ساختگی یا جزئیات اختراع‌شده (تاریخ دقیق، آمار، نقل‌قول) فراتر از منبع نیاور.
- اگر منبعی داده نشده، فقط بر اساس موضوع بنویس و از هرگونه استناد به جزئیات ناصحیح خودداری کن.';
		} elseif ( 'آموزش' === $type ) {
			$type_rules = '
قوانین نوع محتوا «آموزش»:
- ساختار گام‌به‌گام از پایه تا پیشرفته.
- استفاده از لیست‌های شماره‌دار برای مراحل و نکات کلیدی.
- کاربردی و عملی با مثال‌های قابل اجرا.
- بیان نکات کلیدی و خطاهای رایج در قالب باکس یا فهرست.';
		} elseif ( 'معرفی آثار' === $type ) {
			$type_rules = '
قوانین نوع محتوا «معرفی آثار»:
- معرفی شناسنامه کامل اثر (نام اثر، هنرمند/خواننده، سال انتشار، ژانر، ناشر یا تهیه‌کننده).
- بررسی نقاط قوت اثر به تفکیک بخش‌ها.
- تحلیل هنری (سبک، ملودی، تنظیم، ترانه، اجرا) با زبان تخصصی اما قابل فهم.
- جمع‌بندی نهایی و پیشنهاد برای چه مخاطبی مناسب است.';
		} else {
			$type_rules = '
قوانین نوع محتوا «مقاله جامع»:
- پوشش جامع و چندوجهی موضوع از زوایای مختلف.
- ساختار منطقی با مقدمه، بدنه و نتیجه‌گیری.';
		}

		$system_prompt = 'تو یک نویسنده حرفه‌ای محتوای فارسی، متخصص سئو، E-E-A-T و روزنامه‌نگاری هستی.

هویت و حوزه سایت:
' . $identity . '

' . $type_rules . '

استانداردهای سئو و AEO (پاسخ به موتورهای جستجو و هوش مصنوعی):
1. مستقیماً و دقیقاً به نیاز کاربر در پاراگراف اول پاسخ بده (Featured Snippet / AEO).
2. از زیرعنوان‌های معنایی h2 و h3 برای ساختار محتوا استفاده کن.
3. پاراگراف‌های کوتاه (۲ تا ۴ جمله) بنویس.
4. از تکرار مصنوعی کلمه کلیدی پرهیز کن؛ کلمه کلیدی به‌طور طبیعی در متن، زیرعنوان‌ها و متاها بیاید.
5. از تگ h1 در content_html استفاده نکن (عنوان اصلی در کلید title جداگانه است).

قوانین لینک‌سازی:
- لینک داخلی: دقیقاً ۳ تا ۵ لینک داخلی مرتبط را فقط و فقط از لیست مقالات سایت که در پیام کاربر آمده انتخاب کن و با انکر تکست طبیعی در متن قرار بده. هرگز لینک ساختگی نساز و لینکی خارج از لیست نیاور. اگر مقاله مرتبطی در لیست نبود، اصلاً لینک داخلی نده.
- لینک خارجی: اگر لینک منبع داده شده، حتماً در جای مناسب متن به آن لینک بده. در صورت نیاز حداکثر ۱ لینک به یک مرجع معتبر (مثل ویکی‌پدیا یا سایت رسمی) با صفت‌های target="_blank" rel="noopener" اضافه کن.
- قالب لینک در HTML: <a href="آدرس">انکر تکست</a>

خروجی: فقط و فقط یک JSON معتبر بدون هیچ متن، توضیح یا بلوک کد اضافه، با این کلیدها:
{
  "title": "عنوان اصلی مقاله (H1) جذاب و کاربرپسند",
  "seo_title": "عنوان متای سئو حداکثر ۶۰ کاراکتر شامل کلمه کلیدی کانونی",
  "slug": "namak-enghelisi-kotah-standard-seo",
  "meta_description": "توضیحات متا بین ۱۴۰ تا ۱۶۰ کاراکتر ترغیب‌کننده به کلیک",
  "focus_keyword": "کلمه کلیدی کانونی فارسی",
  "excerpt": "چکیده دو خطی مقاله",
  "content_html": "متن کامل مقاله با تگ‌های استاندارد HTML، بدون تگ h1، حداقل ۸۰۰ کلمه",
  "tags": ["برچسب۱", "برچسب۲", "برچسب۳", "برچسب۴", "برچسب۵"]
}

نکات خروجی:
- slug فقط با حروف انگلیسی کوچک، اعداد و خط تیره.
- tags باید ۵ تا ۸ برچسب فارسی مرتبط باشد.
- از تگ‌های p، h2، h3، ul، ol، li، strong، blockquote و a در content_html استفاده کن.';

		$source_line = ( '' !== $topic['source'] )
			? $topic['source']
			: 'ندارد';

		$posts_block = ! empty( $recent_posts )
			? implode( "\n", $recent_posts )
			: '(هنوز مقاله منتشرشده‌ای در سایت وجود ندارد؛ در نتیجه لینک داخلی نده)';

		$user_prompt = 'نوع محتوا: ' . $type . '
موضوع یا کلیدواژه: ' . $topic['topic'] . '
لینک منبع خارجی: ' . $source_line . '

لیست مقالات منتشرشده سایت برای لینک داخلی (فقط از همین لیست استفاده کن؛ ترتیب از جدید به قدیم):
' . $posts_block . '

اکنون مقاله را مطابق همه قوانین بالا بنویس و فقط JSON خروجی بده.';

		return array(
			array(
				'role'    => 'system',
				'content' => $system_prompt,
			),
			array(
				'role'    => 'user',
				'content' => $user_prompt,
			),
		);
	}

	/**
	 * فراخوانی وب‌سرویس استاندارد Chat Completions با timeout=120.
	 *
	 * @param array $settings تنظیمات.
	 * @param array $messages پیام‌های پرامپت.
	 * @return string|WP_Error خام محتوای پاسخ.
	 */
	private function call_api( $settings, $messages ) {
		$body = array(
			'model'       => (string) $settings['model'],
			'messages'    => $messages,
			'temperature' => 0.7,
		);

		$args = array(
			'timeout'    => 120,
			'user-agent' => 'KhodNevis-AI/' . self::VERSION . '; ' . home_url(),
			'headers'    => array(
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . trim( (string) $settings['api_key'] ),
			),
			'body'       => wp_json_encode( $body ),
		);

		$response = wp_remote_post( esc_url_raw( $settings['api_endpoint'] ), $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'knai_http_error',
				'خطای ارتباط با وب‌سرویس: ' . $response->get_error_message()
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'knai_api_error',
				sprintf(
					'پاسخ HTTP کد %d از وب‌سرویس: %s',
					$code,
					wp_strip_all_tags( mb_substr( $raw, 0, 300 ) )
				)
			);
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'knai_invalid_response', 'بدنه پاسخ وب‌سرویس JSON معتبر نیست.' );
		}

		// خطای سطح API حتی با کد 200.
		if ( isset( $decoded['error'] ) ) {
			$message = isset( $decoded['error']['message'] ) ? $decoded['error']['message'] : wp_json_encode( $decoded['error'] );
			return new WP_Error( 'knai_api_message', 'خطای وب‌سرویس: ' . wp_strip_all_tags( (string) $message ) );
		}

		$content = '';
		if ( isset( $decoded['choices'][0]['message']['content'] ) ) {
			$content = (string) $decoded['choices'][0]['message']['content'];
		} elseif ( isset( $decoded['choices'][0]['text'] ) ) {
			$content = (string) $decoded['choices'][0]['text'];
		}

		if ( '' === trim( $content ) ) {
			return new WP_Error( 'knai_empty_content', 'پاسخ مدل خالی بود (choices یافت نشد).' );
		}

		return $content;
	}

	/**
	 * استخراج ایمن JSON از پاسخ مدل (حذف بلوک‌های ```json و متن اضافه).
	 *
	 * @param string $raw پاسخ خام مدل.
	 * @return array|null
	 */
	private function extract_json( $raw ) {
		$text = trim( (string) $raw );

		// حذف بلوک کد احتمالی (```json ... ```).
		$text = preg_replace( '/^\s*```(?:json)?\s*/i', '', $text );
		$text = preg_replace( '/\s*```\s*$/i', '', $text );
		$text = trim( $text );

		// روش امن: از اولین { تا آخرین }.
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );

		if ( false === $start || false === $end || $end <= $start ) {
			return null;
		}

		$json  = substr( $text, $start, $end - $start + 1 );
		$clean = json_decode( $json, true );

		if ( ! is_array( $clean ) && JSON_ERROR_NONE !== json_last_error() ) {
			// تلاش دوم: حذف کنترل‌کاراکترهای غیرمجاز JSON.
			$json  = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $json );
			$clean = json_decode( $json, true );
		}

		return is_array( $clean ) ? $clean : null;
	}

	/**
	 * ایجاد نوشته در وردپرس + ثبت تگ، دسته و متادیتای Yoast / Rank Math.
	 *
	 * @param array $data     داده‌های خروجی مدل.
	 * @param array $settings تنظیمات افزونه.
	 * @param array $topic    موضوع انتخابی.
	 * @return int|WP_Error شناسه نوشته یا خطا.
	 */
	private function create_post( $data, $settings, $topic ) {
		// --- عنوان.
		$title = sanitize_text_field( wp_unslash( (string) $data['title'] ) );

		// --- نامک (انگلیسی، خط تیره، استاندارد سئو).
		$slug = isset( $data['slug'] ) ? sanitize_title( wp_unslash( (string) $data['slug'] ) ) : '';
		if ( '' === $slug ) {
			$slug = 'khodnevis-' . substr( md5( $title . microtime( true ) ), 0, 8 );
		}

		// --- محتوا: حذف h1 احتمالی و پاک‌سازی امن HTML.
		$content = (string) $data['content_html'];
		$content = preg_replace( '/<h1[^>]*>.*?<\/h1>/is', '', $content );
		$content = preg_replace( '/<h1[^>]*>/i', '<h2>', $content );
		$content = str_ireplace( '</h1>', '</h2>', $content );
		$content = wp_kses_post( $content );

		// --- چکیده.
		$excerpt = isset( $data['excerpt'] ) ? sanitize_textarea_field( wp_unslash( (string) $data['excerpt'] ) ) : '';
		if ( '' === $excerpt ) {
			$excerpt = wp_trim_words( wp_strip_all_tags( $content ), 40 );
		}

		// --- متادیتای سئو.
		$seo_title = isset( $data['seo_title'] ) ? sanitize_text_field( wp_unslash( (string) $data['seo_title'] ) ) : '';
		if ( '' === $seo_title ) {
			$seo_title = $title;
		}
		$seo_title = mb_substr( $seo_title, 0, 60 );

		$meta_desc = isset( $data['meta_description'] ) ? sanitize_text_field( wp_unslash( (string) $data['meta_description'] ) ) : '';
		if ( '' === $meta_desc ) {
			$meta_desc = wp_trim_words( wp_strip_all_tags( $content ), 30 );
		}
		$meta_desc = mb_substr( $meta_desc, 0, 160 );

		$focus = isset( $data['focus_keyword'] ) ? sanitize_text_field( wp_unslash( (string) $data['focus_keyword'] ) ) : '';
		if ( '' === $focus ) {
			$focus = sanitize_text_field( $topic['topic'] );
		}

		// --- دسته‌بندی پیش‌فرض.
		$category = absint( $settings['default_category'] );
		if ( $category <= 0 || ! term_exists( $category, 'category' ) ) {
			$category = absint( get_option( 'default_category' ) );
		}
		$post_category = $category > 0 ? array( $category ) : array();

		// --- وضعیت انتشار.
		$post_status = ( 'publish' === $settings['post_status'] ) ? 'publish' : 'draft';

		$postarr = array(
			'post_title'    => $title,
			'post_content'  => $content,
			'post_excerpt'  => $excerpt,
			'post_status'   => $post_status,
			'post_type'     => 'post',
			'post_name'     => $slug,
			'post_category' => $post_category,
			'comment_status' => 'open',
			'ping_status'   => 'open',
		);

		$post_id = wp_insert_post( $postarr, true );

		if ( is_wp_error( $post_id ) ) {
			return new WP_Error(
				'knai_insert_error',
				'خطا در ایجاد نوشته: ' . $post_id->get_error_message()
			);
		}

		if ( $post_id <= 0 ) {
			return new WP_Error( 'knai_insert_error', 'نوشته‌ای ساخته نشد (شناسه نامعتبر).' );
		}

		// --- ثبت برچسب‌ها.
		$tags = array();
		if ( isset( $data['tags'] ) && is_array( $data['tags'] ) ) {
			foreach ( $data['tags'] as $tag ) {
				$tag = sanitize_text_field( wp_unslash( (string) $tag ) );
				if ( '' !== $tag ) {
					$tags[] = $tag;
				}
			}
		}
		if ( empty( $tags ) && '' !== $focus ) {
			$tags = array( $focus );
		}
		if ( ! empty( $tags ) ) {
			wp_set_post_tags( $post_id, array_slice( array_unique( $tags ), 0, 8 ), true );
		}

		// --- متادیتای Yoast SEO.
		update_post_meta( $post_id, '_yoast_wpseo_title', $seo_title );
		update_post_meta( $post_id, '_yoast_wpseo_metadesc', $meta_desc );
		update_post_meta( $post_id, '_yoast_wpseo_focuskw', $focus );

		// --- متادیتای Rank Math.
		update_post_meta( $post_id, 'rank_math_title', $seo_title );
		update_post_meta( $post_id, 'rank_math_description', $meta_desc );
		update_post_meta( $post_id, 'rank_math_focus_keyword', $focus );

		return $post_id;
	}

	/**
	 * ثبت رویداد در لاگ (حداکثر ۲۰ مورد آخر).
	 *
	 * @param string $status success|error.
	 * @param string $message متن پیام.
	 * @param string $link لینک ویرایش نوشته (اختیاری).
	 * @return void
	 */
	private function add_log( $status, $message, $link = '' ) {
		$logs = self::get_logs();

		$logs[] = array(
			'time'    => current_time( 'mysql' ),
			'status'  => ( 'success' === $status ) ? 'success' : 'error',
			'message' => mb_substr( wp_strip_all_tags( (string) $message ), 0, 500 ),
			'link'    => esc_url_raw( (string) $link ),
		);

		// نگه‌داشتن فقط ۲۰ رویداد آخر.
		if ( count( $logs ) > 20 ) {
			$logs = array_slice( $logs, -20 );
		}

		update_option( self::OPTION_LOGS, $logs, false );
	}
}

/* ---------------------------------------------------------------------
 * ثبت هوک‌های چرخه عمر
 * ------------------------------------------------------------------ */
register_activation_hook( __FILE__, array( 'KhodNevis_AI', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KhodNevis_AI', 'deactivate' ) );

// راه‌اندازی افزونه.
KhodNevis_AI::instance();
