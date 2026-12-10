<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Errore "previsto" dello store (prodotto esaurito, carrello vuoto, ordine non modificabile...).
 * Viene restituito al cliente come 422 con il suo messaggio, invece di "Server error.".
 */
class StoreException extends RuntimeException
{
}