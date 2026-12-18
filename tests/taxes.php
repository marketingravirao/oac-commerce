<?php
namespace OAC\Commerce;
if ( 'cli' !== PHP_SAPI ) exit( 1 );
require __DIR__ . '/cart.php';
$checks = 0;
$master_tax = Catalogue::india_estimate( 1549900 );
verify( array( 'subtotal_minor' => 1549900, 'tax_minor' => 278982, 'total_minor' => 1828882 ) === $master_tax, 'screenshot: 15499 + 2789.82 = 18288.82' );
verify( '+ 18% GST for students based in India' === Catalogue::tax_label(), 'GST label makes location condition explicit' );
$sum = Catalogue::totals( array( 'master', 'predictive' ), array( 'master' => array( 'amount_minor' => 1549900 ), 'predictive' => array( 'amount_minor' => 999900 ) ) );
verify( array( 'subtotal_minor' => 2549800, 'tax_minor' => 458964, 'total_minor' => 3008764 ) === $sum, 'multi-course totals' );
verify( 1 === Catalogue::india_estimate( 3 )['tax_minor'], 'fractional paise rounded per course' );
verify( null === Catalogue::totals( array( 'missing' ), array() )['total_minor'], 'unavailable price has no misleading total' );
verify( array( 'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0 ) === Catalogue::totals( array(), array() ), 'empty totals' );
verify( null === Catalogue::india_estimate( PHP_INT_MAX )['total_minor'], 'overflow never becomes an incorrect total' );
echo "PASS: $checks GST estimate checks.\n";
