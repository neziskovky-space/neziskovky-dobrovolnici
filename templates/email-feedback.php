<?php
/**
 * Feedback email. Inline styles + tables only: email clients ignore <style> blocks and modern CSS.
 *
 * @var array $p name, year (one-time send, else 0), opportunity, organization, link_0 … link_5.
 */

defined( 'ABSPATH' ) || exit;

// Per-site branding (Spätná väzba → Nastavenia); site name and icon come from the current site.
$brand  = get_option( 'nvms_color_brand', NVMS_COLOR_BRAND );
$text   = $brand;
$accent = get_option( 'nvms_color_accent', NVMS_COLOR_ACCENT );
$bg     = '#F4F3F7';

$site  = get_bloginfo( 'name' );
$home  = home_url( '/' );
$logo  = apply_filters( 'nvms_email_logo_url', get_option( 'nvms_email_logo' ) ?: get_site_icon_url( 96 ) ); // PNG/JPG only: SVG doesn't render in Gmail/Outlook.
$faces = array( 5 => '😍', 4 => '🙂', 3 => '😐', 2 => '🙁', 1 => '😞' );
$font  = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
?>
<!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title><?php echo esc_html( nvms_subject() ); ?></title>
</head>
<body style="margin:0;padding:0;background:<?php echo esc_attr( $bg ); ?>;">
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">Ako hodnotíte svoju dobrovoľnícku skúsenosť s ponukou <?php echo esc_html( $p['opportunity'] ); ?>? Stačí jedno kliknutie.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:<?php echo esc_attr( $bg ); ?>;">
<tr><td align="center" style="padding:32px 16px;">
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;">

		<!-- Header -->
		<tr><td style="padding:0 8px 24px;">
			<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
				<?php if ( $logo ) : ?>
					<td style="padding-right:12px;vertical-align:middle;"><a href="<?php echo esc_url( $home ); ?>"><img src="<?php echo esc_url( $logo ); ?>" width="40" height="40" alt="" style="display:block;border:0;border-radius:8px;"></a></td>
				<?php endif; ?>
				<td style="vertical-align:middle;"><a href="<?php echo esc_url( $home ); ?>" style="text-decoration:none;color:<?php echo esc_attr( $brand ); ?>;font-family:<?php echo esc_attr( $font ); ?>;font-size:18px;line-height:1.3;font-weight:700;"><?php echo esc_html( $site ); ?></a></td>
			</tr></table>
		</td></tr>

		<!-- Card -->
		<tr><td style="background:#ffffff;border-radius:16px;padding:40px 32px;font-family:<?php echo esc_attr( $font ); ?>;color:<?php echo esc_attr( $text ); ?>;">
			<h1 style="margin:0 0 16px;font-size:24px;line-height:1.3;color:<?php echo esc_attr( $brand ); ?>;">
				<?php echo esc_html( $p['name'] ? 'Dobrý deň, ' . $p['name'] . '!' : 'Dobrý deň!' ); ?>
			</h1>
			<p style="margin:0 0 20px;font-size:16px;line-height:1.6;">
				<?php echo esc_html( ! empty( $p['year'] ) ? 'V roku ' . $p['year'] : 'Nedávno' ); ?> ste sa prihlásili na dobrovoľnícku ponuku. Zaujíma nás, ako to dopadlo – vaša odpoveď nám pomôže zlepšovať dobrovoľnícke ponuky.
			</p>

			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
				<tr><td style="background:<?php echo esc_attr( $bg ); ?>;border-left:4px solid <?php echo esc_attr( $accent ); ?>;border-radius:8px;padding:14px 18px;">
					<div style="font-size:16px;font-weight:700;color:<?php echo esc_attr( $brand ); ?>;"><?php echo esc_html( $p['opportunity'] ); ?></div>
					<?php if ( $p['organization'] ) : ?>
						<div style="font-size:14px;margin-top:4px;"><?php echo esc_html( $p['organization'] ); ?></div>
					<?php endif; ?>
				</td></tr>
			</table>

			<p style="margin:0 0 16px;font-size:17px;font-weight:700;color:<?php echo esc_attr( $brand ); ?>;">Ako hodnotíte svoju dobrovoľnícku skúsenosť?</p>

			<?php foreach ( $faces as $rating => $face ) : ?>
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 10px;">
					<tr><td style="border:2px solid <?php echo esc_attr( $brand ); ?>;border-radius:8px;">
						<a href="<?php echo esc_url( $p[ 'link_' . $rating ] ); ?>" style="display:block;padding:13px 18px;font-size:16px;font-weight:600;color:<?php echo esc_attr( $brand ); ?>;text-decoration:none;">
							<span style="font-size:20px;vertical-align:middle;margin-right:10px;"><?php echo $face; // phpcs:ignore WordPress.Security.EscapeOutput -- static emoji. ?></span>
							<span style="vertical-align:middle;"><?php echo esc_html( nvms_ratings()[ $rating ] ); ?></span>
						</a>
					</td></tr>
				</table>
			<?php endforeach; ?>

			<p style="margin:24px 0 0;padding-top:20px;border-top:1px solid #E7E4EF;font-size:15px;text-align:center;">
				<a href="<?php echo esc_url( $p['link_0'] ); ?>" style="color:<?php echo esc_attr( $text ); ?>;text-decoration:underline;"><?php echo esc_html( nvms_ratings()[0] ); ?></a>
			</p>
		</td></tr>

		<!-- Footer -->
		<tr><td style="padding:24px 16px 0;text-align:center;font-family:<?php echo esc_attr( $font ); ?>;font-size:12px;line-height:1.6;color:#8A84A3;">
			Tento e-mail ste dostali, pretože ste sa prihlásili na dobrovoľnícku ponuku na webe
			<a href="<?php echo esc_url( $home ); ?>" style="color:#8A84A3;"><?php echo esc_html( $site ); ?></a>.
		</td></tr>

	</table>
</td></tr>
</table>
</body>
</html>
