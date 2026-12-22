<?php

return [
    // Wrong PIN tries allowed in a minute before that till (or person) has to wait.
    'max_attempts' => 5,

    // Wrong PIN tries allowed in an hour. Signing in correctly does not reset this one, so
    // nobody can guess all day by using their own PIN in between.
    'max_attempts_per_hour' => 30,

    // Wrong till setup codes allowed from one address in a minute.
    'max_setup_code_attempts' => 10,
];
