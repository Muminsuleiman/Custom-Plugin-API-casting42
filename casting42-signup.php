<?php
/**
 * Plugin Name: Casting42 Signup (Breakdance)
 * Description: Sends form submissions to the Casting42 API v2.
 * Version:     1.1.1
 * Author:      You
 * License:     GPL-2.0+
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'C42_BASE',      'https://casting42.com' );
define( 'C42_AUTH_URL',  C42_BASE . '/api/v2/auth' );
define( 'C42_TALENTS',   C42_BASE . '/api/v2/talents' );
define( 'C42_PHOTO',     C42_BASE . '/talents/upload-photo' );
define( 'C42_TOKEN_TTL', 10 * MINUTE_IN_SECONDS );


add_action( 'admin_menu', function () {
	add_options_page( 'Casting42', 'Casting42', 'manage_options', 'casting42', 'c42_render_settings_page' );
} );

add_action( 'admin_init', function () {
	register_setting( 'c42_settings', 'c42_api_key' );
} );

function c42_render_settings_page() {
	?>
	<div class="wrap">
		<h1>Casting42 Integration</h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'c42_settings' ); ?>
			<table class="form-table">
				<tr>
					<th><label for="c42_api_key">API Key</label></th>
					<td>
						<input type="password" id="c42_api_key" name="c42_api_key"
						       value="<?php echo esc_attr( get_option( 'c42_api_key' ) ); ?>"
						       class="regular-text" autocomplete="off">
						<p class="description">From your Casting42 account → Settings module.</p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
			<hr>
			<h2>Quick test</h2>
			<p>After saving your key, click below to confirm authentication works.</p>
			<p><a class="button" href="<?php echo esc_url( admin_url( 'admin-post.php?action=c42_test_auth' ) ); ?>">Test authentication</a></p>
			<hr>
			<h2>Breakdance usage</h2>
			<p>In Breakdance, build your form with the Form Builder element. Name each field with the exact Casting42 field name (camelCase: <code>firstName</code>, <code>lastName</code>, <code>email</code>, etc.). For the headshot, use a File Upload field named <code>headshot</code>. Then in the form's "Actions after submission", add the <strong>Send to Casting42</strong> action.</p>
		</form>
	</div>
	<?php
}

add_action( 'admin_post_c42_test_auth', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Nope.' );
	}
	delete_transient( 'c42_session_token' );
	$token = c42_get_token();
	if ( is_wp_error( $token ) ) {
		wp_die( 'Auth failed: ' . esc_html( $token->get_error_message() ) );
	}
	wp_die( 'Auth OK. Got a session token (' . esc_html( strlen( $token ) ) . ' chars).' );
} );




function c42_authenticate() {
	$api_key = get_option( 'c42_api_key' );
	if ( empty( $api_key ) ) {
		return new WP_Error( 'c42_nokey', 'API key not configured.' );
	}

	$res = wp_remote_post( C42_AUTH_URL, array(
		'headers' => array(
			'Authorization' => 'Bearer ' . $api_key,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		),
		'body'    => '{}',
		'timeout' => 30,
	) );

	if ( is_wp_error( $res ) ) {
		return $res;
	}
	if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return new WP_Error( 'c42_auth', 'Auth returned ' . wp_remote_retrieve_response_code( $res ) . ': ' . wp_remote_retrieve_body( $res ) );
	}

	$token = wp_remote_retrieve_header( $res, 'response' );
	if ( empty( $token ) ) {
		return new WP_Error( 'c42_auth', 'No Response header on auth reply.' );
	}
	set_transient( 'c42_session_token', $token, C42_TOKEN_TTL );
	return $token;
}

function c42_get_token() {
	$cached = get_transient( 'c42_session_token' );
	if ( $cached ) {
		return $cached;
	}
	return c42_authenticate();
}

function c42_api_request( $method, $url, $args = array(), $retry = true ) {
	$token = c42_get_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}
	$args['method']              = strtoupper( $method );
	$args['timeout']             = $args['timeout'] ?? 30;
	$args['headers']             = $args['headers'] ?? array();
	$args['headers']['Authorization'] = 'Bearer ' . $token;
	if ( ! isset( $args['headers']['Accept'] ) ) {
		$args['headers']['Accept'] = 'application/json';
	}

	$res = wp_remote_request( $url, $args );
	if ( is_wp_error( $res ) ) {
		return $res;
	}

	$code = wp_remote_retrieve_response_code( $res );
	if ( 401 === $code && $retry ) {
		delete_transient( 'c42_session_token' );
		return c42_api_request( $method, $url, $args, false );
	}
	return array(
		'code' => $code,
		'body' => wp_remote_retrieve_body( $res ),
	);
}

function c42_allowed_fields() {
	return array(
		'firstName', 'lastName', 'email', 'mobilePhone', 'phoneNumber', 'birthday',
		'addressStreet', 'addressCity', 'addressState', 'addressZipCode', 'addressCountry',
		'stageName', 'website', 'biography',
		'facebookProfileLink', 'instagramProfileLink', 'tiktokProfile',
		'youtubeLink', 'linkedinProfileLink', 'pinterestProfileLink', 'snapchatProfileLink',
		'height', 'weight', 'chestSize', 'waistSize', 'hipSize', 'shoeSize',
		'headSize', 'neckSize', 'dressSize', 'bustSize', 'pantsSize', 'shirtSize',
		'agentFirstName', 'agentLastName', 'agentCompany', 'agentEmail', 'agentTelephone',
	);
}

function c42_submit_talent( array $fields, $file = null ) {
	$allowed = c42_allowed_fields();
	$payload = array();
	foreach ( $fields as $k => $v ) {
		if ( ! in_array( $k, $allowed, true ) || '' === $v || null === $v ) {
			continue;
		}
		if ( 'email' === $k ) {
			$v = sanitize_email( $v );
		} elseif ( 'biography' === $k ) {
			$v = sanitize_textarea_field( $v );
		} else {
			$v = sanitize_text_field( $v );
		}
		$payload[ $k ] = $v;
	}

	foreach ( array( 'firstName', 'lastName', 'email' ) as $req ) {
		if ( empty( $payload[ $req ] ) ) {
			return new WP_Error( 'c42_missing', "Missing required field: $req" );
		}
	}

	// Create talent
	$result = c42_api_request( 'POST', C42_TALENTS, array(
		'headers' => array( 'Content-Type' => 'application/json' ),
		'body'    => wp_json_encode( $payload ),
	) );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	$body = json_decode( $result['body'], true );
	if ( empty( $body['success'] ) || empty( $body['talent']['tag'] ) ) {
		return new WP_Error( 'c42_rejected', 'Casting42 rejected the submission: ' . $result['body'] );
	}
	$talent_tag = $body['talent']['tag'];

	// Upload headshot if present — don't fail the whole submission on photo error.
	if ( is_array( $file ) && ! empty( $file['tmp_name'] ) && UPLOAD_ERR_OK === ( $file['error'] ?? UPLOAD_ERR_OK ) ) {
		$upload = c42_upload_photo( $talent_tag, $file );
		if ( is_wp_error( $upload ) ) {
			error_log( '[Casting42] Photo upload failed for ' . $talent_tag . ': ' . $upload->get_error_message() );
		}
	}

	return array( 'tag' => $talent_tag );
}

function c42_upload_photo( $talent_tag, $file ) {
	$token = c42_get_token();
	if ( is_wp_error( $token ) ) {
		return $token;
	}

	$contents = @file_get_contents( $file['tmp_name'] );
	if ( false === $contents ) {
		return new WP_Error( 'c42_read', 'Could not read uploaded file.' );
	}

	$boundary = wp_generate_password( 24, false );
	$filename = sanitize_file_name( $file['name'] ?? 'headshot.jpg' );
	$mime     = ! empty( $file['type'] ) ? $file['type'] : 'application/octet-stream';

	$body  = '';
	$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"image\"; filename=\"{$filename}\"\r\nContent-Type: {$mime}\r\n\r\n{$contents}\r\n";
	$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"talent_tag\"\r\n\r\n{$talent_tag}\r\n";
	$body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"is_profile_picture\"\r\n\r\ntrue\r\n";
	$body .= "--{$boundary}--\r\n";

	$res = wp_remote_post( C42_PHOTO, array(
		'headers' => array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
			'Accept'        => 'application/json',
		),
		'body'    => $body,
		'timeout' => 60,
	) );

	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$code = wp_remote_retrieve_response_code( $res );
	if ( $code < 200 || $code >= 300 ) {
		return new WP_Error( 'c42_photo', 'Upload returned ' . $code . ': ' . wp_remote_retrieve_body( $res ) );
	}
	return true;
}


add_action( 'init', function () {
	if ( ! function_exists( '\Breakdance\Forms\Actions\registerAction' )
		|| ! class_exists( '\Breakdance\Forms\Actions\Action' ) ) {
		return; // Breakdance not installed/active — that's fine.
	}

	// Define the class only now, after we know the Breakdance base class exists.
	if ( ! class_exists( 'Casting42FormAction' ) ) {
		class Casting42FormAction extends \Breakdance\Forms\Actions\Action {

			public static function name() {
				return 'Send to Casting42';
			}

			public static function slug() {
				return 'casting42_send';
			}

			public function run( $form, $settings, $extra ) {
				$fields = array();
				if ( is_array( $form ) ) {
					foreach ( $form as $field ) {
						if ( ! is_array( $field ) ) {
							continue;
						}
						$name = $field['name'] ?? null;
						if ( ! $name ) {
							continue;
						}
						$fields[ $name ] = $field['value'] ?? '';
					}
				}

				$headshot = null;
				$files    = $extra['files'] ?? array();
				if ( is_array( $files ) ) {
					foreach ( $files as $key => $f ) {
						$candidate = is_array( $f ) && isset( $f['tmp_name'] ) ? $f : null;
						if ( ! $candidate && is_array( $f ) ) {
							$candidate = reset( $f ) ?: null;
						}
						if ( $candidate && ! empty( $candidate['tmp_name'] ) ) {
							if ( 'headshot' === $key ) {
								$headshot = $candidate;
								break;
							}
							if ( ! $headshot && ! empty( $candidate['type'] ) && 0 === strpos( $candidate['type'], 'image/' ) ) {
								$headshot = $candidate;
							}
						}
					}
				}

				$result = c42_submit_talent( $fields, $headshot );
				if ( is_wp_error( $result ) ) {
					error_log( '[Casting42] Breakdance submission failed: ' . $result->get_error_message() );
					return array( 'type' => 'error', 'message' => 'Casting42: ' . $result->get_error_message() );
				}
				return array( 'type' => 'success', 'message' => 'Submitted to Casting42 (tag: ' . $result['tag'] . ')' );
			}
		}
	}

	\Breakdance\Forms\Actions\registerAction( new Casting42FormAction() );
} );


add_shortcode( 'casting42_signup', 'c42_render_form' );

function c42_render_form() {
	ob_start();
	?>
	<form id="c42-signup-form" class="c42-form" enctype="multipart/form-data" novalidate>
		<?php wp_nonce_field( 'c42_submit', 'c42_nonce' ); ?>
		<p><label>First name *<br><input type="text" name="firstName" required></label></p>
		<p><label>Last name *<br><input type="text" name="lastName" required></label></p>
		<p><label>Email *<br><input type="email" name="email" required></label></p>
		<p><label>Mobile phone<br><input type="tel" name="mobilePhone" placeholder="+31..."></label></p>
		<p><label>Date of birth<br><input type="date" name="birthday"></label></p>
		<p><label>City<br><input type="text" name="addressCity"></label></p>
		<p><label>Country<br><input type="text" name="addressCountry"></label></p>
		<p><label>Height (cm)<br><input type="number" name="height"></label></p>
		<p><label>Weight (kg)<br><input type="number" name="weight"></label></p>
		<p><label>Short bio<br><textarea name="biography" rows="4"></textarea></label></p>
		<p><label>Headshot (jpg/png)<br><input type="file" name="headshot" accept="image/*"></label></p>
		<p style="position:absolute;left:-9999px;" aria-hidden="true">
			<label>Leave blank<input type="text" name="websiteUrl" tabindex="-1" autocomplete="off"></label>
		</p>
		<p>
			<label>
				<input type="checkbox" name="consent" required>
				I consent to my personal data being stored and processed by the casting agency (GDPR).
			</label>
		</p>
		<p><button type="submit">Sign up</button></p>
		<div class="c42-status" role="status" aria-live="polite"></div>
	</form>
	<script>
	( function () {
		const form   = document.getElementById( 'c42-signup-form' );
		const status = form.querySelector( '.c42-status' );
		const endpoint = '<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>';
		form.addEventListener( 'submit', async function ( e ) {
			e.preventDefault();
			status.textContent = 'Submitting…';
			const fd = new FormData( form );
			fd.append( 'action', 'c42_submit' );
			try {
				const res  = await fetch( endpoint, { method: 'POST', body: fd, credentials: 'same-origin' } );
				const data = await res.json();
				if ( data.success ) {
					status.textContent = 'Thanks! Your application has been received.';
					form.reset();
				} else {
					const msg = data.data && data.data.message ? data.data.message : 'please try again.';
					status.textContent = 'Something went wrong: ' + msg;
				}
			} catch ( err ) {
				status.textContent = 'Network error. Please try again.';
			}
		} );
	} )();
	</script>
	<?php
	return ob_get_clean();
}

add_action( 'wp_ajax_c42_submit',        'c42_handle_shortcode_submit' );
add_action( 'wp_ajax_nopriv_c42_submit', 'c42_handle_shortcode_submit' );

function c42_handle_shortcode_submit() {
	if ( ! check_ajax_referer( 'c42_submit', 'c42_nonce', false ) ) {
		wp_send_json_error( array( 'message' => 'Invalid request.' ), 400 );
	}
	if ( ! empty( $_POST['websiteUrl'] ) ) {
		wp_send_json_success( array( 'message' => 'ok' ) ); // silent honeypot pass
	}
	if ( empty( $_POST['consent'] ) ) {
		wp_send_json_error( array( 'message' => 'Consent is required.' ), 422 );
	}

	// Collect all allowed fields from POST
	$fields = array();
	foreach ( c42_allowed_fields() as $k ) {
		if ( isset( $_POST[ $k ] ) ) {
			$fields[ $k ] = wp_unslash( $_POST[ $k ] );
		}
	}

	$file = null;
	if ( ! empty( $_FILES['headshot']['tmp_name'] ) && UPLOAD_ERR_OK === $_FILES['headshot']['error'] ) {
		$file = $_FILES['headshot'];
	}

	$result = c42_submit_talent( $fields, $file );
	if ( is_wp_error( $result ) ) {
		error_log( '[Casting42] Shortcode submission failed: ' . $result->get_error_message() );
		wp_send_json_error( array( 'message' => 'Submission failed.' ), 502 );
	}
	wp_send_json_success( array( 'message' => 'Submitted.', 'tag' => $result['tag'] ) );
}
