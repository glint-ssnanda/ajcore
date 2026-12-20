<?php
/**
 * Insurance REST API under /ops/insurance (AJOps calls it through its /api/insurance proxy). No wp-admin screens.
 * The public upload page is AJCore_Insurance_Links (?ajins=<token>).
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

class AJCore_Insurance_API {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'ajcore_ops_modules', array( __CLASS__, 'ops_modules' ) );
		add_filter( 'ajcore_ops_sections', array( __CLASS__, 'ops_sections' ) );
		add_filter( 'ajcore_ops_route_sections', array( __CLASS__, 'ops_route_sections' ) );
		add_filter( 'ajcore_ops_counts', array( __CLASS__, 'ops_counts' ) );
		add_filter( 'ajcore_endpoint_catalog', array( __CLASS__, 'catalog' ) );
	}

	public static function ops_modules( $m ) {
		$m = (array) $m;
		if ( AJCore_Insurance_Store::enabled() ) {
			$m[] = 'insurance';
		}
		return $m;
	}

	public static function ops_sections( $s ) {
		$s              = (array) $s;
		$s['insurance'] = 'Insurance';
		return $s;
	}

	public static function ops_route_sections( $m ) {
		$m              = (array) $m;
		$m['insurance'] = 'insurance';
		return $m;
	}

	/** Badge: uploads waiting for review. */
	public static function ops_counts( $counts ) {
		if ( ! AJCore_Insurance_Store::enabled() ) {
			return $counts;
		}
		try {
			AJCore_Insurance_Store::ensure_schema();
			$n = self::pending_count();
			$counts['insurance'] = array( 'value' => $n, 'label' => 'Insurance uploads to review', 'alert' => $n > 0 );
		} catch ( \Throwable $e ) {
			// Counts are optional.
		}
		return $counts;
	}

	private static function pending_count() {
		$db = AJCore_Insurance_Store::db();
		return (int) $db->get_var( 'SELECT COUNT(*) FROM `' . AJCore_Insurance_Store::t( 'documents' ) . "` WHERE deleted_at IS NULL AND parse_status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	public static function catalog( $c ) {
		$add = array(
			array( 'GET', '/ops/insurance/status', 'Settings, policy types, mail profiles, uploads waiting, and why the tenant / owner lists are empty if they are.' ),
			array( 'POST', '/ops/insurance/settings', 'Save Insurance settings (enabled, expiring window, renters requirements, link site and email texts, our owners).' ),
			array( 'GET', '/ops/insurance/board', 'group=renters|properties|owners|ours (properties = owners + ours, one row per building): one row per tenant, owner or our property with its current policy, status (active, expiring, expired, missing, ...) and upload-link state.' ),
			array( 'GET', '/ops/insurance/parties', 'Tenants, owners and properties from the Rentec copy (for pickers).' ),
			array( 'GET', '/ops/insurance/policies/{id}', 'One policy with its documents and history.' ),
			array( 'GET', '/ops/insurance/policies/{id}/history', 'Every email and file that names the policy, its terms, payments with receipt numbers, and older policies of the same property.' ),
			array( 'POST', '/ops/insurance/policies/{id}/payments', 'Add a payment (date, amount, receipt_no), or take back one staff added (remove = its id). Returns the history.' ),
			array( 'POST', '/ops/insurance/policies', 'Create a policy, or update one with id. Optional document_ids[] are filed on it.' ),
			array( 'POST', '/ops/insurance/policies/{id}/delete', 'Delete a policy (soft); its documents go back to Uploads.' ),
			array( 'GET', '/ops/insurance/documents', 'status=pending (default) | all; party_key=: uploaded documents.' ),
			array( 'POST', '/ops/insurance/documents', 'Upload a document (multipart: file, policy_id or grp + party_key).' ),
			array( 'GET', '/ops/insurance/documents/{id}/file', 'The document file (download=1 to save).' ),
			array( 'POST', '/ops/insurance/documents/{id}', 'File a document on a policy (policy_id), mark it not a policy (status=not_policy), back to pending, or delete (delete=1).' ),
			array( 'GET', '/ops/insurance/links/preview', 'party_key=: the upload-link email as it will be sent (to, subject, body).' ),
			array( 'GET', '/ops/insurance/inbox', 'insurance@ emails (Mail Pipeline) and insurance files in Rentec, with what was read from them, the policies they propose and a state.' ),
			array( 'POST', '/ops/insurance/inbox/{id}/{fetch|read|edit|file|done|ignore|reopen}', 'id: email number or rentec-{account}-{file id}. fetch: text and PDFs from Zoho, or the Rentec file; read: save the policies AJOps extracted (policies[], texts{}); edit: correct one field of it (index, field, value), kept when read again; file: create / update the policy (index); ignore: not ours, also for other emails about the same policy number.' ),
			array( 'POST', '/ops/insurance/inbox/file-ready', 'File every ready proposal.' ),
			array( 'POST', '/ops/insurance/inbox/auto-run', 'AJOps reports its hourly AI read: read, failed, error.' ),
			array( 'POST', '/ops/insurance/documents/{id}/read', 'Save the policy AJOps extracted from an uploaded document.' ),
			array( 'POST', '/ops/insurance/links/send', 'Email the upload link: party_key, to[], subject, body.' ),
		);
		foreach ( $add as $a ) {
			$c[] = array( 'surface' => 'OPS', 'method' => $a[0], 'path' => $a[1], 'auth' => 'Admin', 'purpose' => $a[2], 'app' => 'OPS insurance' );
		}
		return $c;
	}

	public static function routes() {
		$ns  = AJCore_Extensions::rest_namespace();
		$ops = array( 'AJCore_Extensions', 'can_manage_ops' );
		$r   = static function ( $path, $method, $cb ) use ( $ns, $ops ) {
			register_rest_route( $ns, '/ops/insurance' . $path, array( 'methods' => $method, 'callback' => array( __CLASS__, $cb ), 'permission_callback' => $ops ) );
		};
		$r( '/status', 'GET', 'status' );
		$r( '/settings', 'POST', 'save_settings' );
		$r( '/board', 'GET', 'board' );
		$r( '/parties', 'GET', 'parties' );
		$r( '/policies/(?P<id>\d+)', 'GET', 'policy_get' );
		$r( '/policies/(?P<id>\d+)/history', 'GET', 'policy_history' );
		$r( '/policies/(?P<id>\d+)/payments', 'POST', 'policy_payment' );
		$r( '/policies', 'POST', 'policy_save' );
		$r( '/policies/(?P<id>\d+)/delete', 'POST', 'policy_delete' );
		$r( '/documents', 'GET', 'documents' );
		$r( '/documents', 'POST', 'document_upload' );
		$r( '/documents/(?P<id>\d+)/file', 'GET', 'document_file' );
		$r( '/documents/(?P<id>\d+)', 'POST', 'document_update' );
		$r( '/links/preview', 'GET', 'link_preview' );
		$r( '/links/send', 'POST', 'link_send' );
		$r( '/inbox', 'GET', 'inbox' );
		$r( '/inbox/file-ready', 'POST', 'inbox_file_ready' );
		$r( '/inbox/auto-run', 'POST', 'inbox_auto_run' );
		$r( '/inbox/(?P<id>\d+|rentec-[\w-]+-\d+)/(?P<do>fetch|read|edit|file|done|ignore|reopen)', 'POST', 'inbox_do' );
		$r( '/documents/(?P<id>\d+)/read', 'POST', 'document_read' );
	}

	private static function body( WP_REST_Request $req ) {
		$b = $req->get_json_params();
		return is_array( $b ) ? $b : (array) $req->get_body_params();
	}

	/** Every call but status/settings needs the module on. */
	private static function off() {
		return AJCore_Insurance_Store::enabled() ? null : new WP_Error( 'ajcore_insurance_off', 'Insurance is turned off (AJOps → Settings → Insurance).', array( 'status' => 409 ) );
	}

	// ── status / settings ───────────────────────────────────────────────────────

	public static function status() {
		AJCore_Insurance_Store::ensure_schema();
		$p = AJCore_Insurance_Store::parties();
		return rest_ensure_response( array(
			'settings'      => AJCore_Insurance_Store::settings(),
			'types'         => AJCore_Insurance_Store::TYPES,
			'mail_profiles' => AJCore_Insurance_Store::mail_profiles(),
			'pending'       => self::pending_count(),
			'owners'        => array_map( static function ( $o ) {
				return array( 'key' => (string) $o['key'], 'name' => (string) $o['name'], 'properties' => count( (array) ( $o['properties'] ?? array() ) ) );
			}, $p['owners'] ),
			'parties_note'  => $p['note'],
			'site'          => AJCore_Insurance_Store::site(),
		) );
	}

	public static function save_settings( WP_REST_Request $req ) {
		AJCore_Insurance_Store::ensure_schema();
		return rest_ensure_response( array( 'settings' => AJCore_Insurance_Store::save_settings( self::body( $req ) ) ) );
	}

	public static function parties() {
		if ( $e = self::off() ) {
			return $e;
		}
		return rest_ensure_response( array_diff_key( AJCore_Insurance_Store::parties(), array( 'former' => 1, 'places' => 1 ) ) ); // only used for matching
	}

	// ── board ───────────────────────────────────────────────────────────────────

	/**
	 * One row per tenant (renters), owner (owners) or our property (ours), each with the best policy on file: the
	 * live one expiring last, else the most recent. Ours also lists policies not tied to one of our properties (company
	 * policies). status: the policy's status, or "missing" when there is none.
	 */
	public static function board( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		// 'properties' = Owners and Ours in one list (one row per building); the other values are a stored policy group.
		$grp      = 'properties' === $req->get_param( 'group' ) || in_array( $req->get_param( 'group' ), AJCore_Insurance_Store::GROUPS, true ) ? (string) $req->get_param( 'group' ) : 'renters';
		$s        = AJCore_Insurance_Store::settings();
		$p        = AJCore_Insurance_Store::parties();
		$policies = 'properties' === $grp ? array_merge( AJCore_Insurance_Store::policies( 'ours' ), AJCore_Insurance_Store::policies( 'owners' ) ) : AJCore_Insurance_Store::policies( $grp );
		$links    = AJCore_Insurance_Links::all();
		$pending  = array();
		$db       = AJCore_Insurance_Store::db();
		foreach ( (array) $db->get_results( 'SELECT party_key, property_key, COUNT(*) AS n FROM `' . AJCore_Insurance_Store::t( 'documents' ) . "` WHERE deleted_at IS NULL AND parse_status = 'pending' GROUP BY party_key, property_key", ARRAY_A ) as $d ) { // phpcs:ignore WordPress.DB.PreparedSQL
			$k             = '' !== $d['party_key'] ? $d['party_key'] : 'p:' . $d['property_key'];
			$pending[ $k ] = ( $pending[ $k ] ?? 0 ) + (int) $d['n'];
		}
		$rank = array( 'active' => 0, 'expiring' => 1, 'no_date' => 2, 'expired' => 3, 'cancelled' => 4 );
		$best = static function ( array $list ) use ( $rank ) {
			usort( $list, static function ( $a, $b ) use ( $rank ) {
				$ra = $rank[ $a['status'] ] ?? 9;
				$rb = $rank[ $b['status'] ] ?? 9;
				return $ra !== $rb ? $ra - $rb : strcmp( (string) $b['expiry_date'], (string) $a['expiry_date'] );
			} );
			return $list ? $list[0] : null;
		};
		$by = static function ( $field ) use ( $policies ) {
			$out = array();
			foreach ( $policies as $pol ) {
				if ( '' !== (string) $pol[ $field ] ) {
					$out[ $pol[ $field ] ][] = $pol;
				}
			}
			return $out;
		};
		$row = static function ( $key, $name, $email, $prop_key, $prop_label, $kind, array $list ) use ( $best, $links, $pending ) {
			$pol = $best( $list );
			return array(
				'key'            => $key,
				'name'           => $name,
				'email'          => $email,
				'property_key'   => $prop_key,
				'property_label' => $prop_label,
				'kind'           => $kind,
				'policy'         => $pol,
				'policy_count'   => count( $list ),
				'status'         => $pol ? $pol['status'] : 'missing',
				'link'           => '' !== $key && isset( $links[ $key ] ) ? $links[ $key ] : null,
				'pending'        => (int) ( $pending[ '' !== $key ? $key : 'p:' . $prop_key ] ?? 0 ),
			);
		};
		$rows = array();
		$used = array();
		if ( 'renters' === $grp ) {
			// One row per property (unit): its tenants together. The row's key is the first tenant's (links and policies
			// typed in the row file under that tenant); the best policy of any tenant there counts for the household.
			$by_party = $by( 'party_key' );
			$by_home  = $by( 'property_key' );
			$homes    = array();
			foreach ( $p['tenants'] as $t ) {
				$hk             = '' !== (string) $t['property_key'] ? 'p:' . $t['property_key'] : 't:' . $t['key'];
				$homes[ $hk ][] = $t;
			}
			foreach ( $homes as $list ) {
				$first  = $list[0];
				$pols   = array();
				$people = array();
				$link   = null;
				$wait   = 0;
				foreach ( $list as $t ) {
					$pols     = array_merge( $pols, $by_party[ $t['key'] ] ?? array() );
					$people[] = array( 'key' => (string) $t['key'], 'name' => (string) $t['name'], 'email' => (string) $t['email'] );
					$used[ (string) $t['key'] ] = true;
					$link     = $link ? $link : ( $links[ $t['key'] ] ?? null );
					$wait    += (int) ( $pending[ $t['key'] ] ?? 0 );
				}
				$emails = array_values( array_unique( array_filter( array_map( static function ( $x ) {
					return strtolower( trim( $x['email'] ) );
				}, $people ) ) ) );
				$r            = $row( (string) $first['key'], implode( ', ', array_column( $people, 'name' ) ), implode( ', ', $emails ), (string) $first['property_key'], (string) $first['property_label'], (string) ( $first['kind'] ?? '' ), $pols );
				$r['suite_label'] = (string) ( $first['suite_label'] ?? '' );
				$r['tenants'] = $people;
				// Ended policies of earlier tenants of this home: kept on its row, never counted as the household's policy.
				$r['old'] = array();
				foreach ( '' !== (string) $first['property_key'] ? $by_home[ $first['property_key'] ] ?? array() : array() as $x ) {
					if ( in_array( $x['status'], array( 'expired', 'cancelled' ), true ) && ! AJCore_Insurance_Store::party( (string) $x['party_key'] ) ) {
						$r['old'][]                = array( 'id' => (int) $x['id'], 'name' => (string) $x['party_name'], 'expiry_date' => (string) $x['expiry_date'] );
						$used[ 'id:' . $x['id'] ] = true;
					}
				}
				$r['link']    = $link;
				$r['pending'] = $wait;
				$rows[]       = $r;
			}
		} elseif ( 'properties' === $grp ) {
			// Every building (AJCore-RA leaves out VO, Alliance, Registered Agent). Ours = owner marked as us in Settings.
			// Policies by property; a building without one takes its owner's policy filed without a property.
			$by_prop  = $by( 'property_key' );
			$by_party = $by( 'party_key' );
			$owners   = array();
			foreach ( $p['owners'] as $o ) {
				$owners[ (string) $o['key'] ] = $o;
			}
			foreach ( $p['properties'] as $prop ) {
				$ok    = (string) ( $prop['owner_key'] ?? '' );
				$ours  = '' !== $ok && in_array( $ok, $s['our_owners'], true );
				$owner = $owners[ $ok ] ?? null;
				$list  = $by_prop[ $prop['key'] ] ?? array();
				if ( ! $list && $owner ) {
					$list = array_values( array_filter( $by_party[ $ok ] ?? array(), static function ( $x ) {
						return '' === (string) $x['property_key'];
					} ) );
					foreach ( $list as $x ) {
						$used[ 'id:' . $x['id'] ] = true;
					}
				}
				foreach ( $list as $x ) {
					$used[ 'id:' . $x['id'] ] = true;
				}
				$r        = $row( $ours ? '' : $ok, $owner ? (string) $owner['name'] : '', $owner && ! $ours ? (string) $owner['email'] : '', (string) $prop['key'], (string) $prop['label'], $ours ? 'ours' : 'owner', $list );
				$r['grp'] = $ours ? 'ours' : 'owners';
				$rows[]   = $r;
			}
			foreach ( $policies as $pol ) { // company policies, sold buildings, owners without a building in Rentec
				if ( ! isset( $used[ 'id:' . $pol['id'] ] ) ) {
					$r             = $row( (string) $pol['party_key'], (string) $pol['party_name'], '', (string) $pol['property_key'], (string) $pol['property_label'], 'ours' === $pol['grp'] && '' === (string) $pol['property_key'] ? 'company' : 'other', array( $pol ) );
					$r['grp']      = (string) $pol['grp'];
					$r['detached'] = true;
					$rows[]        = $r;
				}
			}
			$policies = array(); // placed above
		} elseif ( 'owners' === $grp ) {
			$by_party = $by( 'party_key' );
			foreach ( $p['owners'] as $o ) {
				if ( in_array( (string) $o['key'], $s['our_owners'], true ) ) {
					continue;
				}
				$labels                     = array_map( static function ( $x ) {
					return (string) $x['label'];
				}, (array) ( $o['properties'] ?? array() ) );
				$rows[]                     = $row( (string) $o['key'], (string) $o['name'], (string) $o['email'], '', implode( '; ', $labels ), count( $labels ) . ' ' . ( 1 === count( $labels ) ? 'property' : 'properties' ), $by_party[ $o['key'] ] ?? array() );
				$used[ (string) $o['key'] ] = true;
			}
		} else {
			// Ours: every property whose owner is marked as us, one row each (policies matched by property).
			$by_prop = $by( 'property_key' );
			foreach ( $p['properties'] as $prop ) {
				if ( ! in_array( (string) ( $prop['owner_key'] ?? '' ), $s['our_owners'], true ) ) {
					continue;
				}
				$rows[]                          = $row( '', '', '', (string) $prop['key'], (string) $prop['label'], 'property', $by_prop[ $prop['key'] ] ?? array() );
				$used[ 'p:' . $prop['key'] ] = true;
			}
		}
		// Policies whose tenant, owner or property is not in the list (moved out, company policies, no Rentec): one row each.
		foreach ( $policies as $pol ) {
			if ( isset( $used[ 'id:' . $pol['id'] ] ) ) {
				continue; // on its home's row
			}
			$k = 'ours' === $grp ? 'p:' . $pol['property_key'] : (string) $pol['party_key'];
			if ( ( 'ours' === $grp && '' === (string) $pol['property_key'] ) || '' === $k || ! isset( $used[ $k ] ) ) {
				$rows[] = array_merge( $row( (string) $pol['party_key'], (string) $pol['party_name'], '', (string) $pol['property_key'], (string) $pol['property_label'], 'other', array( $pol ) ), array( 'detached' => true ) );
			}
		}
		$mail = AJCore_Insurance_Mail::waiting();
		foreach ( $rows as &$r ) { // emails in the Inbox about this tenant / building
			$r['mail'] = 0;
			foreach ( isset( $r['tenants'] ) ? array_column( $r['tenants'], 'key' ) : array( 'renters' === $grp || 'owners' === $grp ? $r['key'] : $r['property_key'] ) as $k ) {
				$r['mail'] += empty( $r['detached'] ) ? (int) ( $mail[ $k ] ?? 0 ) : 0;
			}
		}
		unset( $r );
		$counts = array( 'missing' => 0, 'expiring' => 0, 'expired' => 0, 'active' => 0, 'pending' => 0 );
		foreach ( $rows as $r ) {
			if ( isset( $counts[ $r['status'] ] ) ) {
				$counts[ $r['status'] ]++;
			}
			$counts['pending'] += $r['pending'] > 0 ? 1 : 0;
		}
		return rest_ensure_response( array(
			'group'        => $grp,
			'rows'         => $rows,
			'counts'       => $counts,
			'parties_note' => $p['note'],
			'link_days'    => (int) $s['link_days'],
		) );
	}

	// ── policies ────────────────────────────────────────────────────────────────

	public static function policy_get( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		$pol = AJCore_Insurance_Store::policy( (int) $req['id'] );
		if ( ! $pol ) {
			return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
		}
		$db   = AJCore_Insurance_Store::db();
		$docs = (array) $db->get_results( $db->prepare( 'SELECT * FROM `' . AJCore_Insurance_Store::t( 'documents' ) . '` WHERE policy_id = %d AND deleted_at IS NULL ORDER BY id DESC', (int) $pol['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$hist = (array) $db->get_results( $db->prepare( 'SELECT action, detail, user_login, created_at FROM `' . AJCore_Insurance_Store::t( 'changes' ) . '` WHERE policy_id = %d ORDER BY id DESC LIMIT 50', (int) $pol['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response( array(
			'policy'    => AJCore_Insurance_Store::policy_out( $pol ),
			'documents' => array_map( array( 'AJCore_Insurance_Store', 'document_out' ), $docs ),
			'history'   => $hist,
		) );
	}

	public static function policy_history( WP_REST_Request $req ) {
		$e = self::off();
		return $e ? $e : self::reply( AJCore_Insurance_History::get( (int) $req['id'] ) );
	}

	public static function policy_payment( WP_REST_Request $req ) {
		$e = self::off();
		return $e ? $e : self::reply( AJCore_Insurance_History::payment( (int) $req['id'], self::body( $req ) ) );
	}

	public static function policy_save( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$b   = self::body( $req );
		$id  = (int) ( $b['id'] ?? 0 );
		$out = AJCore_Insurance_Store::save_policy( $b, $id );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		// Documents filed on it (from Uploads): they take the policy's party and property.
		foreach ( array_map( 'intval', (array) ( $b['document_ids'] ?? array() ) ) as $doc_id ) {
			self::file_document( $doc_id, $out );
		}
		if ( ! empty( $b['mail_id'] ) ) { // made by hand from an Inbox email: that email is settled
			AJCore_Insurance_Mail::done( (string) $b['mail_id'], true );
		}
		return rest_ensure_response( array( 'policy' => $out ) );
	}

	public static function policy_delete( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		$id = (int) $req['id'];
		if ( ! AJCore_Insurance_Store::policy( $id ) ) {
			return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
		}
		$db = AJCore_Insurance_Store::db();
		$db->update( AJCore_Insurance_Store::t( 'policies' ), array( 'deleted_at' => AJCore_Insurance_Store::now() ), array( 'id' => $id ) );
		$db->update( AJCore_Insurance_Store::t( 'documents' ), array( 'policy_id' => 0, 'parse_status' => 'pending', 'reviewed_at' => null ), array( 'policy_id' => $id ) );
		AJCore_Insurance_Store::log( 'policy_delete', $id );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/** Files a document on a policy: it takes the policy's party and property. */
	public static function file_document( $doc_id, array $policy ) {
		if ( ! AJCore_Insurance_Store::document( $doc_id ) ) {
			return;
		}
		AJCore_Insurance_Store::db()->update( AJCore_Insurance_Store::t( 'documents' ), array(
			'policy_id'      => (int) $policy['id'],
			'grp'            => (string) $policy['grp'],
			'party_key'      => (string) $policy['party_key'],
			'party_name'     => mb_substr( (string) $policy['party_name'], 0, 191 ),
			'property_key'   => (string) $policy['property_key'],
			'property_label' => mb_substr( (string) $policy['property_label'], 0, 255 ),
			'parse_status'   => 'done',
			'reviewed_at'    => AJCore_Insurance_Store::now(),
			'reviewed_by'    => AJCore_Insurance_Store::user_login(),
		), array( 'id' => (int) $doc_id ) );
		AJCore_Insurance_Store::log( 'document_filed', (int) $policy['id'], (int) $doc_id );
	}

	// ── documents ───────────────────────────────────────────────────────────────

	public static function documents( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$db    = AJCore_Insurance_Store::db();
		$where = 'deleted_at IS NULL';
		if ( 'all' !== $req->get_param( 'status' ) ) {
			$where .= " AND parse_status = 'pending'";
		}
		$party = (string) $req->get_param( 'party_key' );
		if ( '' !== $party ) {
			$where .= $db->prepare( ' AND party_key = %s', $party );
		}
		$rows = (array) $db->get_results( 'SELECT * FROM `' . AJCore_Insurance_Store::t( 'documents' ) . "` WHERE {$where} ORDER BY id DESC LIMIT 500", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response( array( 'documents' => array_map( array( 'AJCore_Insurance_Store', 'document_out' ), $rows ) ) );
	}

	/** Staff upload: multipart file (one), plus policy_id, or grp + party_key / property_key for Uploads. */
	public static function document_upload( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$files = $req->get_file_params();
		$f     = $files['file'] ?? null;
		if ( ! is_array( $f ) || UPLOAD_ERR_OK !== (int) ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( (string) $f['tmp_name'] ) ) {
			return new WP_Error( 'ajcore_insurance_file', 'Choose a file.', array( 'status' => 400 ) );
		}
		if ( (int) $f['size'] > AJCore_Insurance_Links::MAX_BYTES ) {
			return new WP_Error( 'ajcore_insurance_file', 'The file is too large (15 MB maximum).', array( 'status' => 400 ) );
		}
		$name  = sanitize_file_name( (string) $f['name'] );
		$check = wp_check_filetype_and_ext( (string) $f['tmp_name'], $name, AJCore_Insurance_Store::file_types() );
		if ( empty( $check['type'] ) || empty( $check['ext'] ) ) {
			return new WP_Error( 'ajcore_insurance_file', 'Only PDFs and photos are accepted.', array( 'status' => 400 ) );
		}
		$meta = array( 'source' => 'staff' );
		$pid  = (int) $req->get_param( 'policy_id' );
		if ( $pid ) {
			$pol = AJCore_Insurance_Store::policy( $pid );
			if ( ! $pol ) {
				return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
			}
			$meta = array_merge( $meta, array_intersect_key( $pol, array_flip( array( 'grp', 'party_key', 'party_name', 'property_key', 'property_label' ) ) ), array( 'policy_id' => $pid ) );
		} else {
			$key   = (string) $req->get_param( 'party_key' );
			$party = '' !== $key ? AJCore_Insurance_Store::party( $key ) : null;
			$meta['grp'] = in_array( $req->get_param( 'grp' ), AJCore_Insurance_Store::GROUPS, true ) ? (string) $req->get_param( 'grp' ) : ( $party ? $party['grp'] : '' );
			if ( $party ) {
				$meta = array_merge( $meta, array( 'party_key' => $key, 'party_name' => $party['name'], 'property_key' => $party['property_key'], 'property_label' => $party['property_label'] ) );
			}
		}
		$id = AJCore_Insurance_Store::add_document( array( 'name' => $name, 'tmp' => (string) $f['tmp_name'], 'size' => (int) $f['size'], 'type' => $check['type'], 'ext' => $check['ext'] ), $meta );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		if ( $pid ) { // a file already stored elsewhere (same contents) is filed on this policy too
			$doc = AJCore_Insurance_Store::document( $id );
			if ( $doc && (int) $doc['policy_id'] !== $pid ) {
				self::file_document( $id, AJCore_Insurance_Store::policy_out( AJCore_Insurance_Store::policy( $pid ) ) );
			}
		}
		return rest_ensure_response( array( 'document' => AJCore_Insurance_Store::document_out( AJCore_Insurance_Store::document( $id ) ) ) );
	}

	/** Streams the file. Only the site that stored it can (it is the Master for upload links). */
	public static function document_file( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		$doc = AJCore_Insurance_Store::document( (int) $req['id'] );
		if ( ! $doc ) {
			return new WP_Error( 'ajcore_insurance_document', 'Document not found.', array( 'status' => 404 ) );
		}
		$path = AJCore_Insurance_Store::document_path( $doc );
		if ( '' === $path ) {
			return new WP_Error( 'ajcore_insurance_document', 'The file is stored on ' . $doc['owner_site'] . '.', array( 'status' => 409 ) );
		}
		$name = rawurlencode( (string) $doc['filename'] );
		nocache_headers();
		header( 'Content-Type: ' . ( '' !== (string) $doc['mime'] ? $doc['mime'] : 'application/octet-stream' ) );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Content-Disposition: ' . ( $req->get_param( 'download' ) ? 'attachment' : 'inline' ) . "; filename*=UTF-8''" . $name );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	public static function document_update( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		$id  = (int) $req['id'];
		$doc = AJCore_Insurance_Store::document( $id );
		if ( ! $doc ) {
			return new WP_Error( 'ajcore_insurance_document', 'Document not found.', array( 'status' => 404 ) );
		}
		$b  = self::body( $req );
		$db = AJCore_Insurance_Store::db();
		$t  = AJCore_Insurance_Store::t( 'documents' );
		if ( ! empty( $b['delete'] ) ) {
			// The row stays (soft delete); the file is kept too, so a mistake can be undone by hand.
			$db->update( $t, array( 'deleted_at' => AJCore_Insurance_Store::now() ), array( 'id' => $id ) );
			AJCore_Insurance_Store::log( 'document_delete', (int) $doc['policy_id'], $id );
		} elseif ( ! empty( $b['policy_id'] ) ) {
			$pol = AJCore_Insurance_Store::policy( (int) $b['policy_id'] );
			if ( ! $pol ) {
				return new WP_Error( 'ajcore_insurance_policy', 'Policy not found.', array( 'status' => 404 ) );
			}
			self::file_document( $id, AJCore_Insurance_Store::policy_out( $pol ) );
		} elseif ( isset( $b['status'] ) && in_array( $b['status'], array( 'pending', 'not_policy' ), true ) ) {
			$db->update( $t, array(
				'parse_status' => (string) $b['status'],
				'policy_id'    => 0,
				'reviewed_at'  => 'pending' === $b['status'] ? null : AJCore_Insurance_Store::now(),
				'reviewed_by'  => 'pending' === $b['status'] ? '' : AJCore_Insurance_Store::user_login(),
			), array( 'id' => $id ) );
			AJCore_Insurance_Store::log( 'document_' . $b['status'], (int) $doc['policy_id'], $id );
		} else {
			return new WP_Error( 'ajcore_insurance_document', 'Nothing to change.', array( 'status' => 400 ) );
		}
		$doc = $db->get_row( $db->prepare( "SELECT * FROM `{$t}` WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return rest_ensure_response( array( 'document' => AJCore_Insurance_Store::document_out( $doc ) ) );
	}

	// ── links ───────────────────────────────────────────────────────────────────

	public static function link_preview( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$out = AJCore_Insurance_Links::preview( (string) $req->get_param( 'party_key' ) );
		return is_wp_error( $out ) ? $out : rest_ensure_response( $out );
	}

	public static function link_send( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$b   = self::body( $req );
		$to  = is_array( $b['to'] ?? null ) ? $b['to'] : preg_split( '/[;, ]+/', (string) ( $b['to'] ?? '' ) );
		$out = AJCore_Insurance_Links::send( (string) ( $b['party_key'] ?? '' ), (array) $to, (string) ( $b['subject'] ?? '' ), (string) ( $b['body'] ?? '' ) );
		return is_wp_error( $out ) ? $out : rest_ensure_response( array( 'link' => $out ) );
	}

	// ── inbox (insurance@ emails) ───────────────────────────────────────────────

	private static function reply( $out ) {
		return is_wp_error( $out ) ? $out : rest_ensure_response( $out );
	}

	public static function inbox() {
		$e = self::off();
		return $e ? $e : self::reply( AJCore_Insurance_Mail::inbox() );
	}

	public static function inbox_file_ready() {
		$e = self::off();
		return $e ? $e : self::reply( AJCore_Insurance_Mail::file_ready() );
	}

	public static function inbox_auto_run( WP_REST_Request $req ) {
		$e = self::off();
		return $e ? $e : self::reply( AJCore_Insurance_Mail::auto_run( self::body( $req ) ) );
	}

	public static function inbox_do( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		$id = (string) $req['id']; // an email's number, or "rentec-<account>-<file id>"
		$b  = self::body( $req );
		switch ( (string) $req['do'] ) {
			case 'fetch':
				return self::reply( AJCore_Insurance_Mail::fetch( $id ) );
			case 'read':
				return self::reply( AJCore_Insurance_Mail::save_read( $id, $b ) );
			case 'edit':
				return self::reply( AJCore_Insurance_Mail::edit( $id, $b ) );
			case 'file':
				return self::reply( AJCore_Insurance_Mail::file( $id, (int) ( $b['index'] ?? 0 ) ) );
			default:
				return self::reply( AJCore_Insurance_Mail::done( $id, 'reopen' !== $req['do'], 'ignore' === $req['do'] ) );
		}
	}

	public static function document_read( WP_REST_Request $req ) {
		if ( $e = self::off() ) {
			return $e;
		}
		AJCore_Insurance_Store::ensure_schema();
		$out = AJCore_Insurance_Mail::save_document_read( (int) $req['id'], self::body( $req ) );
		return self::reply( is_wp_error( $out ) ? $out : array( 'document' => $out ) );
	}
}
