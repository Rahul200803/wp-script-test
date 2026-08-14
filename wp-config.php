<?php
/**
 * The base configuration for WordPress
 *
 * The wp-config.php creation script uses this file during the installation.
 * You don't have to use the website, you can copy this file to "wp-config.php"
 * and fill in the values.
 *
 * This file contains the following configurations:
 *
 * * Database settings
 * * Secret keys
 * * Database table prefix
 * * ABSPATH
 *
 * @link https://developer.wordpress.org/advanced-administration/wordpress/wp-config/
 *
 * @package WordPress
 */

// ** Database settings - You can get this info from your web host ** //
/** The name of the database for WordPress */
define( 'DB_NAME', 'wp_script_test' );

/** Database username */
define( 'DB_USER', 'root' );

/** Database password */
define( 'DB_PASSWORD', 'root' );

/** Database hostname */
define( 'DB_HOST', 'localhost:8889' );

/** Database charset to use in creating database tables. */
define( 'DB_CHARSET', 'utf8mb4' );

/** The database collate type. Don't change this if in doubt. */
define( 'DB_COLLATE', '' );

/**#@+
 * Authentication unique keys and salts.
 *
 * Change these to different unique phrases! You can generate these using
 * the {@link https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service}.
 *
 * You can change these at any point in time to invalidate all existing cookies.
 * This will force all users to have to log in again.
 *
 * @since 2.6.0
 */
define( 'AUTH_KEY',         'fL^a7Sy^mW+{ml/o=kjq^!vA&k=wroXW7i?.zj`;vBYwe]L+Z.%W+E3{5Vi878M#' );
define( 'SECURE_AUTH_KEY',  '<wUUL4Q4ML>Q]eQ%US4)2J y{zb2Lau!hUEuSmb o$=F0(+1a`bx%$M@WsR(]G?*' );
define( 'LOGGED_IN_KEY',    '(Sg*}gv0|X#zwSZHgU#u0|ru>d+1--$+vG<*Znn@r )`@GEPU9m**(]h2g~I`5y7' );
define( 'NONCE_KEY',        'b[.lZd;M#G0?8%G*RTf$K<FJ[nal<:BtRW@A2>~)xC8ZS6_9wr/bG)K7>p|:U@IK' );
define( 'AUTH_SALT',        '=@S{0XJ_-/!`=f~-%_Eb]rU7fUorwmvtMZ,|?~z0e;eo5/Yb{H|q<d[!$vwXqtFN' );
define( 'SECURE_AUTH_SALT', 'C]<FW$Oh@U5G;5~US P=G|a;SBaFu=Bc]9q~NHu8ANy1J9&xMfuof<URGY+xc[w/' );
define( 'LOGGED_IN_SALT',   ';Sz>/O0ncH(IAkw+F[Z@|=^It>w|}1<z8vT;-070rqvHJB%rJVw4$mfZaLgS1-C8' );
define( 'NONCE_SALT',       ' `=?<DM1fp@O57[*pq3sHc^l:#8{PC]cigysL~9L]xh5^IPLHlpaQjQt/d6Z7qw(' );

/**#@-*/

/**
 * WordPress database table prefix.
 *
 * You can have multiple installations in one database if you give each
 * a unique prefix. Only numbers, letters, and underscores please!
 *
 * At the installation time, database tables are created with the specified prefix.
 * Changing this value after WordPress is installed will make your site think
 * it has not been installed.
 *
 * @link https://developer.wordpress.org/advanced-administration/wordpress/wp-config/#table-prefix
 */
$table_prefix = 'wp_';

/**
 * For developers: WordPress debugging mode.
 *
 * Change this to true to enable the display of notices during development.
 * It is strongly recommended that plugin and theme developers use WP_DEBUG
 * in their development environments.
 *
 * For information on other constants that can be used for debugging,
 * visit the documentation.
 *
 * @link https://developer.wordpress.org/advanced-administration/debug/debug-wordpress/
 */
define( 'WP_DEBUG', false );

/* Add any custom values between this line and the "stop editing" line. */



/* That's all, stop editing! Happy publishing. */

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';
