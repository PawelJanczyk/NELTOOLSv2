<?php

namespace App\Services;

use RuntimeException;

/** Shopify odrzuciło dane (userErrors) — na pewno nic nie zostało zapisane, można poprawić i ponowić. */
class ShopifyUserErrors extends RuntimeException {}
