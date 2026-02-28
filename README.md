# Adminer SQL Ollama Plugin

## Overview

The **Adminer SQL Ollama Plugin** integrates local AI models via Ollama
directly into the SQL command interface of Adminer.

This allows you to generate, complete, and assist with SQL queries using
a local AI model --- without sending your database structure or data to
any external server.

It works similarly to the `sql-gemini` plugin, but everything runs
**100% locally**, ensuring **maximum privacy and security**.

------------------------------------------------------------------------

## Features

-   AI-powered SQL generation using Ollama
-   Fully local execution --- no external API required
-   Integrated with Adminer's native autocomplete system
-   Access to your database schema for accurate query generation
-   Lightweight and easy to install
-   Privacy-friendly: your schema never leaves your machine

------------------------------------------------------------------------

## Tested Model

In my tests, the small model:

    qwen2.5-coder:3b

produced **excellent results**, with fast responses. If you go for larger
models, you may get high-quality SQL generation.

------------------------------------------------------------------------

## Requirements

-   Adminer
-   Ollama installed and running

Example:

    ollama pull qwen2.5-coder:3b

------------------------------------------------------------------------

## Installation

Place the plugin file into:

    adminer-plugins/

Example:

    adminer/
    ├── adminer.php
    ├── adminer-plugins.php
    └── adminer-plugins/
        └── sql-ollama.php

------------------------------------------------------------------------

## Configuration

Edit:

    adminer-plugins.php

Example:

``` php
<?php

return array(

    new AdminerSqlOllama('http://127.0.0.1:11434', 'qwen2.5-coder:3b')

);
```

------------------------------------------------------------------------


## Demonstration

AI-generated SQL queries based on natural language prompts, with access to the database schema for accurate results.

![Demo: AI SQL Generation](demo1.gif)

Autocomplete suggestions, providing relevant SQL keywords, table names, and column names as you type.

![Demo: Autocomplete Integration](demo2.gif)


## Privacy

Everything runs locally. Your schema is never sent externally.

------------------------------------------------------------------------

## Support the Developer

If this plugin helped you, you can buy me a coffee by clicking here (PayPal):
[Buy me a coffee](https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=guisaldanha@gmail.com&item_name=Buy%20a%20coffee)


## License

Free distribution allowed, keeping the developer credit.

Developer: Guilherme Saldanha\
Website: https://guisaldanha.com/

------------------------------------------------------------------------

Enjoy 🚀
