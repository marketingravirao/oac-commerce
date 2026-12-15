<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ );

class Config {
	public static function staging() { return true; }
	public const HOST = 'staging.onlineastrologyclasses.com';
}
class GHL_API {}
class Verification {}
class Mappings {}

require __DIR__ . '/../includes/class-account.php';

function check( bool $condition, string $label ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: $label\n" );
		exit( 1 );
	}
	++$GLOBALS['checks'];
}

$checks = 0;
check( 2592000 === Account::cookie_expiration( 172800, 42, true ), 'remembered session lasts 30 days' );
check( 172800 === Account::cookie_expiration( 172800, 42, false ), 'nonremembered session unchanged' );

$method = new \ReflectionMethod( Account::class, 'origin' );
$method->setAccessible( true );
$GLOBALS['_SERVER'] = array();
$origin = &$GLOBALS['_SERVER'];
$_SERVER = $origin;
check( false === $method->invoke( null ), 'missing auth origin denied' );
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
$_SERVER['HTTP_X_OAC_AUTH'] = '1';
check( false === $method->invoke( null ), 'foreign auth origin denied' );
$_SERVER['HTTP_ORIGIN'] = 'https://staging.onlineastrologyclasses.com';
check( true === $method->invoke( null ), 'approved staging origin allowed' );

$logout = new \ReflectionMethod( Account::class, 'secure_login' );
check( $logout->getNumberOfRequiredParameters() === 1, 'secure login requires a user identity' );

echo "PASS: $checks focused account security checks.\n";
