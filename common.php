<?php

require_once 'formatting.php';

function get_directory_by_type( $type ) {
	switch ( $type ) {
		case 'readme':
			return 'readmes';
		case 'all':
			return 'plugins';
	}
}

function read_last_revision( $type ) {
	$directory = get_directory_by_type( $type );

	if ( file_exists( $directory . '/.last-revision' ) ) {
		return (int) file_get_contents( $directory . '/.last-revision' );
	} else {
		return 0;
	}
}

function write_last_revision( $type, $revision ) {
	$directory = get_directory_by_type( $type );

	file_put_contents(
		$directory . '/.last-revision',
		"$revision\n"
	);
}

function download_plugins( $type, $plugin_names, $is_partial_sync ) {
	try {
		return download_plugins_internal( $type, $plugin_names, $is_partial_sync );
	} catch ( Exception $e ) {
		echo $e->getMessage() . "\n";
		exit( 1 );
	}
}

function download_plugins_internal( $type, $plugin_names, $is_partial_sync ) {
	// Number of simultaneous downloads, and requests per second across all of
	// them
	global $parallel, $rate;

	// Data structures defined previously for partial sync
	global $plugins, $revisions;

	if ( $is_partial_sync ) {
		$current_revision = $revisions[ count( $revisions ) - 1 ]['number'];
	}

	$stats = array(
		'total'   => count( $plugin_names ),
		'updated' => 0,
		'failed'  => 0,
	);

	$download_path = get_directory_by_type( $type ) . '/.to_download';
	file_put_contents(
		$download_path,
		implode( "\n", $plugin_names )
	);

	// Start each run at the requested rate, rather than one an earlier run
	// lowered.
	@unlink( get_directory_by_type( $type ) . '/.rate_limit' );

	// Start `xargs` to process plugin downloads in parallel.
	$descriptors = array(
		0 => array( 'file', $download_path, 'r' ), // `xargs` will read from this file
		1 => array( 'pipe', 'w' ),                 // `xargs` will write to stdout
		2 => STDERR,
	);
	$xargs = proc_open(
		"xargs -n 1 -P $parallel ./download $type $rate",
		$descriptors,
		$pipes
	);

	// Track which plugins are in progress and when they were started
	$in_progress = array();

	// Process output from `./download` script instances (newline-delimited
	// JSON messages).
	while ( ( $line = fgets( $pipes[1] ) ) !== false ) {
		$line = trim( $line );
		$data = json_decode( $line, true );
		if ( ! $data || ! $data['type'] || ! $data['plugin'] ) {
			throw new Exception(
				"Invalid progress update message: $line"
			);
		}

		$plugin = $data['plugin'];

		switch ( $data['type'] ) {
			case 'start':
				$in_progress[ $plugin ] = array(
					'started'       => time(),
					'download_path' => $data['download_path'],
					'download_url'  => $data['download_url'],
				);
				// No further action; go back to while() above
				continue 2;
			case 'done':
				$status = ' OK ';
				$stats['updated']++;
				unset( $in_progress[ $plugin ] );
				break;
			case 'fail':
				$status = 'FAIL';
				$stats['failed']++;
				file_put_contents(
					get_directory_by_type( $type ) . '/.failed_downloads',
					"$plugin\n",
					FILE_APPEND
				);
				unset( $in_progress[ $plugin ] );
				break;
			case 'error':
				throw new Exception(
					'Error from download script: ' . $data['details']
				);
			default:
				throw new Exception(
					'Unrecognized update type: ' . $data['type']
				);
		}

		$percent = str_pad(
			number_format(
				100 * ( $stats['updated'] + $stats['failed'] ) / $stats['total'],
				1
			) . '%',
			6, ' ', STR_PAD_LEFT
		) . '%'; // sprintf placeholder

		$message1 = "[$status] $percent  %s";
		$message2 = null;
		$m_plugin2 = null;

		if ( $is_partial_sync ) {
			// Look through each revision associated with this plugin and
			// un-mark the plugin as having a pending update.
			foreach ( $plugins[ $plugin ] as $index ) {
				unset( $revisions[ $index ]['to_update'][ $plugin ] );
			}
			// Look for revisions that have no more plugins left to update.
			$last_revision = $current_revision;
			for ( $i = count( $revisions ) - 1; $i >= 0; $i-- ) {
				if ( empty( $revisions[ $i ]['to_update'] ) ) {
					$current_revision = $revisions[ $i ]['number'];
					array_pop( $revisions );
				} else {
					break;
				}
			}
			if ( $current_revision !== $last_revision ) {
				$message2 = "-> local copy now at r$current_revision";
				write_last_revision( $type, $current_revision );
			}
		}

		if ( $is_partial_sync && ! $message2 ) {
			// The svn revision of the local copy should advance throughout a
			// partial sync, but sometimes this takes a while when we're
			// waiting on a large download.  Try to show progress in this case.
			$rev_waiting = $revisions[ count( $revisions ) - 1 ];
			foreach ( $in_progress as $p_plugin => &$p_info ) {
				if (
					isset( $rev_waiting['to_update'][ $p_plugin ] ) &&
					time() > $p_info['started'] + 30
				) {
					if ( ! isset( $p_info['size'] ) ) {
						// Do a HEAD request for the plugin zip
						exec(
							"wget '$p_info[download_url]' --spider 2>&1",
							$p_output
						);
						$match = preg_match(
							'#^Length: ([0-9]+) #m',
							implode( "\n", $p_output ),
							$p_size
						);
						$p_info['size'] = $match ? (int) $p_size[1] : 0;
						// "Note that if the array already contains some
						// elements, exec() will append to the end of the
						// array."  Yay PHP!
						unset( $p_output, $p_size );
					}
					$p_percent = '';
					if ( ! empty( $p_info['size'] ) ) {
						clearstatcache();
						$file_size = @filesize( $p_info['download_path'] );
						$p_percent = ' '
							. floor( $file_size * 100 / $p_info['size'] )
							. '%%';
					}
					$message2 = "[%s$p_percent]";
					$m_plugin2 = $p_plugin;
				}
			}
			unset( $p_info );
		}

		echo fit_message( $message1, $plugin, $message2, $m_plugin2 ) . "\n";
	}

	fclose( $pipes[1] );

	$status = proc_get_status( $xargs );
	if ( $status['running'] ) {
		throw new Exception(
			'xargs should not still be running'
		);
	}
	if ( $status['exitcode'] ) {
		throw new Exception(
			'unexpected xargs exit code: ' . $status['exitcode']
		);
	}

	proc_close( $xargs );

	return $stats;
}

/**
 * Names of files and folders that AI agents load as instructions or
 * configuration.
 *
 * They're matched after case folding, at any depth.  Folders hold rules,
 * skills, commands, or MCP servers.
 */
function get_agent_instruction_names() {
	return array(
		// Shared by Codex, Jules, OpenCode, Zed, and others.
		'agents.md',
		'agents.override.md',
		'.agents',
		'.agent',
		// Claude Code
		'claude.md',
		'claude.local.md',
		'.claude',
		'.mcp.json',
		// Amp
		'agent.md',
		// Codex
		'.codex',
		// Gemini CLI
		'gemini.md',
		'.gemini',
		// Qwen Code
		'qwen.md',
		'.qwen',
		// Crush
		'crush.md',
		'crush.local.md',
		'crush.json',
		'.crush.json',
		// OpenCode
		'opencode.json',
		'opencode.jsonc',
		'.opencode',
		// Warp
		'warp.md',
		// Cursor
		'.cursorrules',
		'.cursor',
		// Windsurf
		'.windsurfrules',
		'.windsurf',
		// Cline
		'.clinerules',
		// Roo Code
		'.roorules',
		'.roomodes',
		'.roo',
		// Kilo Code
		'.kilocode',
		'.kilocodemodes',
		// Continue
		'.continuerules',
		'.continue',
		// Zed
		'.rules',
		// Goose
		'.goosehints',
		// Kiro
		'.kiro',
		// JetBrains Junie
		'.junie',
		// Amazon Q
		'.amazonq',
		// Augment
		'.augment-guidelines',
		'.augment',
		// OpenHands
		'.openhands_instructions',
		'.openhands',
		// Trae
		'.trae',
		// Aider
		'.aider.conf.yml',
		// JetBrains AI Assistant
		'.aiassistant',
		// Qoder
		'.qoder',
		// Factory
		'.factory',
		// iFlow CLI
		'iflow.md',
		// CodeBuddy
		'codebuddy.md',
		// Replit
		'replit.md',
	);
}

/**
 * Paths of agent instruction files and folders whose names are only special
 * inside one folder.
 */
function get_agent_instruction_paths() {
	return array(
		// GitHub Copilot
		'.github/copilot-instructions.md',
		'.github/instructions',
		'.github/prompts',
		'.github/chatmodes',
		'.github/agents',
		'.github/skills',
		'.github/hooks',
		// VS Code
		'.vscode/mcp.json',
		// Firebase Studio
		'.idx/airules.md',
		// Zed
		'.zed/settings.json',
		// Amp
		'.amp/settings.json',
	);
}

/**
 * Fold `$name` the way a case-insensitive filesystem matches names.
 *
 * APFS folds more than ASCII, so a file named `AGENTſ.md`, with a long s,
 * opens as `AGENTS.md`.
 */
function fold_file_name( $name ) {
	if ( function_exists( 'mb_convert_case' ) && defined( 'MB_CASE_FOLD' ) ) {
		return mb_convert_case( $name, MB_CASE_FOLD, 'UTF-8' );
	}

	return strtolower( $name );
}

function is_agent_instruction_path( $directory, $entry ) {
	static $names = null;
	if ( $names === null ) {
		$names = array_flip( get_agent_instruction_names() );
	}

	$folded_entry = fold_file_name( $entry );
	if ( isset( $names[ $folded_entry ] ) ) {
		return true;
	}

	// Cline and Roo Code also load per-mode rules, like `.roorules-code`.
	foreach ( array( '.clinerules-', '.roorules-' ) as $prefix ) {
		if ( strpos( $folded_entry, $prefix ) === 0 ) {
			return true;
		}
	}

	$path = fold_file_name( $directory . '/' . $entry );
	foreach ( get_agent_instruction_paths() as $suffix ) {
		if ( substr( $path, -strlen( $suffix ) - 1 ) === '/' . $suffix ) {
			return true;
		}
	}

	return false;
}

/**
 * Rename the agent instruction files and folders under `$directory` to
 * `<name>.untrusted`.
 *
 * Plugin authors control these files, and some agents load them on their own
 * when they read a nearby file.  Renaming them keeps the text searchable, but
 * agents no longer load it.
 *
 * @param array $renamed Receives the paths that were renamed.
 *
 * @return array The paths that couldn't be renamed.
 */
function quarantine_agent_files( $directory, &$renamed = array() ) {
	$failed = array();
	$entries = @scandir( $directory );
	if ( $entries === false ) {
		return array( $directory );
	}

	foreach ( $entries as $entry ) {
		if ( $entry === '.' || $entry === '..' ) {
			continue;
		}

		$path = $directory . '/' . $entry;

		if ( is_agent_instruction_path( $directory, $entry ) ) {
			// A plugin can ship its own `.untrusted` file, and renaming over it
			// would hide the original.
			$target = $path . '.untrusted';
			for ( $suffix = 2; file_exists( $target ) || is_link( $target ); $suffix++ ) {
				$target = $path . '.untrusted-' . $suffix;
			}

			if ( @rename( $path, $target ) ) {
				$renamed[] = $path;

				// Harnesses load a nested file like `.claude/CLAUDE.md`
				// whatever its parent is named.
				if ( is_dir( $target ) && ! is_link( $target ) ) {
					$failed = array_merge( $failed, quarantine_agent_files( $target, $renamed ) );
				}
			} else {
				$failed[] = $path;
			}
		} else if ( is_dir( $path ) && ! is_link( $path ) ) {
			$failed = array_merge( $failed, quarantine_agent_files( $path, $renamed ) );
		}
	}

	return $failed;
}
