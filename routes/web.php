<?php

/*
 * No stateful web routes. This is a pure JSON API: the root discovery
 * document and every endpoint live in routes/api.php (the `api` middleware
 * group), so requests never touch session/cookie middleware.
 */
