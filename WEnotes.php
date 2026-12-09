<?php
# ex: tabstop=8 shiftwidth=8 noexpandtab
/**
 * @package MediaWiki
 * @subpackage WEnotes
 * @author Jim Tittsler <jim@OERfoundation.org>
 * @licence GPL2
 */

if( !defined( 'MEDIAWIKI' ) ) {
	die( "This file is an extension to the MediaWiki software and cannot be used standalone.\n" );
}

use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;

class APIWEnotes extends ApiBase {

	public static function onParserAfterTidy( &$parser, &$text ) {
		// All WEnotes widget divs share "WEnotes" as their first CSS class, so a
		// single strpos() identifies any page containing a WEnotes widget.
		// MW propagates ParserOutput module registrations to OutputPage so RL
		// emits them on the initial page render, keeping cost off unrelated pages.
		if ( strpos( $text, 'class="WEnotes ' ) === false ) {
			return true;
		}

		// All widgets need the main module (styles + feed script).
		$parser->getOutput()->addModuleStyles( [ 'ext.WEnotes' ] );
		$parser->getOutput()->addModules( [ 'ext.WEnotes' ] );

		// The post form widget also needs its own script module.
		if ( strpos( $text, 'WEnotesPost' ) !== false ) {
			$parser->getOutput()->addModules( [ 'ext.WEnotes.post' ] );
		}
		return true;
	}

	public static function onLoadExtensionSchemaUpdates( DatabaseUpdater $updater ) {
		$dbType = $updater->getDB()->getType();
		if ( $dbType === 'mysql' || $dbType === 'sqlite' ) {
			$updater->addExtensionTable( 'wenotes', __DIR__ . '/sql/wenotes.sql' );
			$updater->addExtensionTable( 'wenotes_avatars', __DIR__ . '/sql/wenotes_avatars.sql' );
			$updater->addExtensionTable( 'wenotes_tags', __DIR__ . '/sql/wenotes_tags.sql' );
		}
		return true;
	}

	/**
	 * Find the avatar image named in a user page's personal infobox
	 * ({{Infobox personal}}, {{Infobox_personal}} or {{InfoBox}}, with
	 * a Photo= or image= field).
	 *
	 * @param string $wikitext
	 * @return string file name (without namespace), or '' if none found
	 */
	public static function extractAvatar( $wikitext ) {
		if ( !preg_match( '/\{\{\s*info[ _]?box[ _a-z]*\s*(?=[|}])/i', $wikitext, $m, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		// the infobox runs to its matching }}
		$start = $m[0][1];
		$depth = 0;
		$len = strlen( $wikitext );
		for ( $i = $start; $i < $len - 1; $i++ ) {
			$pair = substr( $wikitext, $i, 2 );
			if ( $pair === '{{' ) {
				$depth++;
				$i++;
			} elseif ( $pair === '}}' ) {
				$depth--;
				$i++;
				if ( $depth === 0 ) {
					break;
				}
			}
		}
		$box = substr( $wikitext, $start, $i - $start + 1 );
		if ( !preg_match( '/\|\s*(?:photo|image)\s*=([^\n]*)/i', $box, $m ) ) {
			return '';
		}
		$value = $m[1];
		if ( preg_match( '/\[\[\s*(?:file|image)\s*:\s*([^|\]]+)/i', $value, $link ) ) {
			$value = $link[1];
		} else {
			$value = preg_replace( '/^\s*(?:file|image)\s*:\s*/i', '', $value );
			$value = explode( '|', $value )[0];
		}
		// drop direction marks some editors leave after the name
		$value = trim( preg_replace( '/[\x{200E}\x{200F}]/u', '', $value ) );
		if ( !preg_match( '/\.(?:jpe?g|png|gif|svg|webp)$/i', $value ) ) {
			return '';
		}
		return $value;
	}

	/**
	 * When a user saves their own user page on the wiki that holds the
	 * WEnotes tables (English), refresh their stored avatar.  Only a
	 * found image replaces the stored one, so an unrecognised page layout
	 * never wipes an avatar.
	 */
	public static function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revisionRecord, $editResult ) {
		global $wgSharedDB, $wgSharedTables;
		// on the Spanish wiki the avatars table is English's
		if ( $wgSharedDB && in_array( 'wenotes_avatars', $wgSharedTables ) ) {
			return true;
		}
		$title = $wikiPage->getTitle();
		// root user pages only (not e.g. User:JimTittsler/WEnotes)
		if ( $title->getNamespace() !== NS_USER || strpos( $title->getText(), '/' ) !== false ) {
			return true;
		}
		$content = $revisionRecord->getContent( SlotRecord::MAIN, RevisionRecord::RAW );
		if ( !( $content instanceof TextContent ) ) {
			return true;
		}
		$avatar = self::extractAvatar( $content->getText() );
		if ( $avatar === '' ) {
			return true;
		}
		$userName = $title->getText();
		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$dbw->update(
			'wenotes_avatars',
			array( 'wea_url' => $avatar ),
			array( 'wea_user_name' => $userName, 'wea_url != ' . $dbw->addQuotes( $avatar ) ),
			__METHOD__
		);
		return true;
	}

	private function injectAvatars( &$rows ) {
		if ( empty( $rows ) ) {
			return;
		}
		$names = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['doc']['from_user'] ) ) {
				$names[] = $row['doc']['from_user'];
			}
		}
		$names = array_values( array_unique( $names ) );
		if ( empty( $names ) ) {
			return;
		}

		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->select(
			'wenotes_avatars',
			array( 'wea_user_name', 'wea_url' ),
			array( 'wea_user_name' => $names ),
			__METHOD__
		);
		$avatarsMap = array();
		foreach ( $res as $avatarRow ) {
			$avatarsMap[$avatarRow->wea_user_name] = $avatarRow->wea_url;
		}

		$resolvedMap = array();
		foreach ( $names as $name ) {
			$avatarVal = isset( $avatarsMap[$name] ) ? $avatarsMap[$name] : null;
			$url = '';
			if ( $avatarVal ) {
				if ( preg_match( '/^https?:\/\//i', $avatarVal ) ) {
					$url = $avatarVal;
				} else {
					$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile($avatarVal );
					if ( $file ) {
						$thumb = $file->transform( array( 'width' => 48 ) );
						if ( $thumb ) {
							$url = $thumb->getUrl();
						}
					}
				}
			}
			$resolvedMap[$name] = $url;
		}

		foreach ( $rows as &$row ) {
			$fromUser = isset( $row['doc']['from_user'] ) ? $row['doc']['from_user'] : null;
			if ( $fromUser && isset( $resolvedMap[$fromUser] ) && $resolvedMap[$fromUser] !== '' ) {
				$row['doc']['profile_image_url'] = $resolvedMap[$fromUser];
			}
		}
	}

	private function injectFavoriteStatus( &$rows ) {
		$currentUser = $this->getUser();
		if ( empty( $rows ) || !$currentUser->isRegistered() ) {
			return;
		}
		$vids = array();
		foreach ( $rows as $row ) {
			$vids[] = $row['id'];
		}
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->select(
			'wevotes',
			array( 'wev_vid', 'wev_vote' ),
			array(
				'wev_user_name' => $currentUser->getName(),
				'wev_vid' => $vids
			),
			__METHOD__
		);
		$myVotes = array();
		foreach ( $res as $voteRow ) {
			$myVotes[$voteRow->wev_vid] = intval( $voteRow->wev_vote );
		}
		foreach ( $rows as &$row ) {
			$vid = $row['id'];
			if ( isset( $myVotes[$vid] ) && $myVotes[$vid] > 0 ) {
				$row['doc']['favorited'] = true;
			}
		}
	}

	// return an array of allowed tags
	private function getTags() {
		global $wgWEnotesTagsNS, $wgWEnotesTagsTitle, $wgWEnotesTags;
		$title = Title::makeTitle( $wgWEnotesTagsNS, $wgWEnotesTagsTitle );
		$wikiPage = new WikiPage( $title );
		$content = $wikiPage->getContent( RevisionRecord::RAW );
		if ( isset($wgWEnotesTagsNS ) && isset( $wgWEnotesTagsTitle ) && ( $content === null ) ) {
			error_log( "WEnotes getTags page ($wgWEnotesTagsNS:$wgWEnotesTagsTitle) is unavailable");
		}
		if ( $content instanceof TextContent ) {
			$text = $content->getText();
			$tags = explode( "\n", $text );
			$tags = array_map( 'trim', $tags );
			$tags = array_filter( $tags, function ( $e ) {
				return ( $e !== '' ) && !preg_match( '/\s*[#;]/', $e );
			} );
			return $tags;
		} elseif ( isset( $wgWEnotesTags ) && is_array( $wgWEnotesTags ) ) {
			return $wgWEnotesTags;
		}
		return array();
	}

	public function __construct( $mainModule, $moduleName ) {
		parent :: __construct( $mainModule, $moduleName, '' );
	}

	public function execute() {
		global $wgServer;
		global $wgWEnotesPostLimit;
		$currentUser = $this->getUser();
		$params = $this->extractRequestParams();
		$id = isset( $params['id'] ) ? $params['id'] : null;
		$mode = $this->getRequestMode();

		if ( $mode === 'get' ) {
			$result = $this->getResult();

			// fetch by list of IDs
			if ( isset( $params['ids'] ) ) {
				$ids = explode( ',', $params['ids'] );
				$ids = array_map( 'trim', $ids );
				$ids = array_filter( $ids );
				if ( empty( $ids ) ) {
					$result->addValue( null, $this->getModuleName(), array(
						'total_rows' => 0,
						'offset' => 0,
						'rows' => array()
					) );
					return;
				}

				$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
				$res = $dbr->select(
					'wenotes',
					array( 'wen_id', 'wen_doc' ),
					array( 'wen_id' => $ids, 'wen_deleted' => 0 ),
					__METHOD__
				);

				$docsMap = array();
				foreach ( $res as $row ) {
					$doc = json_decode( $row->wen_doc, true );
					$doc[ApiResult::META_PRESERVE_KEYS] = array( '_id' );
					// formatversion=1 (the default) turns true into "" (falsy in JS); keep these as true.
					$doc[ApiResult::META_BC_BOOLS] = array( 'we_d', 'favorited' );
					$docsMap[$row->wen_id] = $doc;
				}

				$rows = array();
				foreach ( $ids as $requestedId ) {
					if ( isset( $docsMap[$requestedId] ) ) {
						$rows[] = array(
							'id' => $requestedId,
							'doc' => $docsMap[$requestedId]
						);
					}
				}

				$this->injectFavoriteStatus( $rows );
				$this->injectAvatars( $rows );

				$result->addValue( null, $this->getModuleName(), array(
					'total_rows' => count( $rows ),
					'offset' => 0,
					'rows' => $rows
				) );
				return;
			}

			// query by tag / page / range
			$conds = array();
			$tables = array( 'wenotes' );
			$join_conds = array();

			if ( isset( $params['tag'] ) && $params['tag'] !== '_' ) {
				$tables[] = 'wenotes_tags';
				$conds['wet_tag'] = strtolower( $params['tag'] );
				$join_conds['wenotes_tags'] = array( 'INNER JOIN', 'wen_id = wet_id' );
			}
			if ( isset( $params['page'] ) ) {
				$conds['wen_page'] = $params['page'];
			}

			$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();

			if ( isset( $params['after'] ) ) {
				$afterQuote = $dbr->addQuotes( $params['after'] );
				$conds[] = "( ( wen_deleted = 0 AND wen_timestamp > $afterQuote ) OR ( wen_deleted = 1 AND wen_deleted_at > $afterQuote ) )";
			} else {
				$conds['wen_deleted'] = 0;
				if ( isset( $params['before'] ) ) {
					$conds[] = 'wen_timestamp < ' . $dbr->addQuotes( $params['before'] );
				}
			}

			$limit = intval( $params['limit'] );
			$options = array(
				'ORDER BY' => 'wen_timestamp DESC',
				'LIMIT' => $limit
			);

			$res = $dbr->select(
				$tables,
				array( 'wen_id', 'wen_doc' ),
				$conds,
				__METHOD__,
				$options,
				$join_conds
			);

			$rows = array();
			foreach ( $res as $row ) {
				$doc = json_decode( $row->wen_doc, true );
				$doc[ApiResult::META_PRESERVE_KEYS] = array( '_id' );
				// formatversion=1 (the default) turns true into "" (falsy in JS); keep these as true.
				$doc[ApiResult::META_BC_BOOLS] = array( 'we_d', 'favorited' );
				$rows[] = array(
					'id' => $row->wen_id,
					'doc' => $doc
				);
			}

			$this->injectFavoriteStatus( $rows );
			$this->injectAvatars( $rows );

			$totalRows = count( $rows );
			if ( $totalRows >= $limit ) {
				// Signal to client that there might be more notes
				$totalRows = 999999;
			}

			$result->addValue( null, $this->getModuleName(), array(
				'total_rows' => $totalRows,
				'offset' => 0,
				'rows' => $rows
			) );
			return;
		}

		// Delete/edit mode
		if ( $mode === 'delete' || $id ) {
			$user = $currentUser->getId();
			if ( $user <= 0 ) {
				$this->dieWithError( new RawMessage( 'must be logged in to delete a WEnote' ), 'notloggedin' );
			}
			if ( !$currentUser->isAllowed('delete') ) {
				$this->dieWithError( new RawMessage( 'user not allowed to delete' ), 'nodelete' );
			}

			list($usec, $ts) = explode(' ', microtime());
			$timestamp = date('Y-m-d\TH:i:s.000\Z', $ts);

			$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
			$row = $dbw->selectRow(
				'wenotes',
				array( 'wen_doc' ),
				array( 'wen_id' => $id ),
				__METHOD__
			);

			if ( $row ) {
				$doc = json_decode( $row->wen_doc, true );
				$doc['we_d'] = true;
				$doc['we_d_by'] = $currentUser->getName();
				$doc['we_d_at'] = $timestamp;

				$dbw->update(
					'wenotes',
					array(
						'wen_deleted' => 1,
						'wen_deleted_by' => $currentUser->getName(),
						'wen_deleted_at' => $timestamp,
						'wen_doc' => json_encode( $doc )
					),
					array( 'wen_id' => $id ),
					__METHOD__
				);
			}
			$result = $this->getResult();
			$result->addValue( 'post', $this->getModuleName(), true );
			return;
		}

		// Post mode
		$user = $currentUser->getId();
		if ( $user <= 0 ) {
			$this->dieWithError( new RawMessage( 'must be logged in to post a WEnote' ), 'notloggedin' );
		}
		if (!isset($params['tag'])) {
			$this->dieWithError( new RawMessage( 'tag argument not supplied' ), 'missingtag' );
		}
		$tag = strtolower($params['tag']);
		if (!in_array($tag, $this->getTags())) {
			$this->dieWithError( new RawMessage( 'unrecognized tag' ), 'badtag' );
		}
		if (!isset($params['text'])) {
			$this->dieWithError( new RawMessage( 'text argument not supplied' ), 'missingtext' );
		}
		if (strlen($params['text']) > $wgWEnotesPostLimit) {
			$this->dieWithError( new RawMessage( 'text posting too long' ), 'toolong' );
		}
		$inreplyto = '';
		if (isset($params['reply'])) {
			$inreplyto = preg_replace('/[^a-z0-9]/i',
				'', $params['reply']);
			if ($inreplyto <> $params['reply']) {
				$this->dieWithError( new RawMessage( 'invalid reply id' ), 'invalidreplyid' );
			}
		}
		$inreplyroot = '';
		if (isset($params['root'])) {
			$inreplyroot = preg_replace('/[^a-z0-9]/i',
				'', $params['root']);
			if ($inreplyroot !== $params['root']) {
				$this->dieWithError( new RawMessage( 'invalid reply id' ), 'invalidreplyid' );
			}
		}

		list($usec, $ts) = explode(' ', microtime());

		// retrieve user avatar url/filename from wenotes_avatars table
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$avatarRow = $dbr->selectRow(
			'wenotes_avatars',
			array( 'wea_url' ),
			array( 'wea_user_name' => $currentUser->getName() ),
			__METHOD__
		);

		if ( $avatarRow ) {
			$imgurl = $avatarRow->wea_url;
		} else {
			// First post for this user. Perform a local scan of their user page for an avatar.
			$userName = $currentUser->getName();
			$title = Title::makeTitle( NS_USER, $userName );
			$wikiPage = new WikiPage( $title );
			$avatar = '';
			if ( $wikiPage->exists() ) {
				$content = $wikiPage->getContent( RevisionRecord::RAW );
				if ( $content instanceof TextContent ) {
					$avatar = self::extractAvatar( $content->getText() );
				}
			}
			// Cache the extracted avatar file name (or empty string if none found)
			$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
			$dbw->insert(
				'wenotes_avatars',
				array(
					'wea_user_name' => $userName,
					'wea_url' => $avatar
				),
				__METHOD__
			);
			$imgurl = $avatar;
		}

		// Resolve filename/URL to a valid web URL
		$resolvedImgUrl = '';
		if ( $imgurl ) {
			if ( preg_match( '/^https?:\/\//i', $imgurl ) ) {
				$resolvedImgUrl = $imgurl;
			} else {
				$file = MediaWikiServices::getInstance()->getRepoGroup()->findFile($imgurl );
				if ( $file ) {
					$thumb = $file->transform( array( 'width' => 48 ) );
					if ( $thumb ) {
						$resolvedImgUrl = $thumb->getUrl();
					}
				}
			}
		}

		// Extract all tags (primary tag + hashtags from text)
		$tags = array( strtolower( $params['tag'] ) );
		if ( preg_match_all( '/#([a-zA-Z0-9_]+)/', $params['text'], $matches ) ) {
			foreach ( $matches[1] as $match ) {
				$tags[] = strtolower( $match );
			}
		}
		$tags = array_values( array_unique( $tags ) );

		$data = array(
			'from_user' => $currentUser->getName(),
			'from_user_name' => $currentUser->getRealName(),
			'created_at' => date('r', $ts),
			'profile_image_url' => $resolvedImgUrl,
			'text' => $params['text'],
			// seconds + 6 digits of microseconds ($usec is "0.xxxxxxxx")
			'id' => $ts . substr( $usec, 2, 6 ),
			'profile_url' => $wgServer. '/User:' . $currentUser->getTitleKey(),
			'we_source' => 'wikieducator',
			'we_tags' => $tags,
			'we_timestamp' => date('Y-m-d\TH:i:s.000\Z', $ts)
		);
		$data['_id'] = $data['id'];

		// if email adr available, store gravatar hash
		$email = $currentUser->getEmail();
		if ($email <> '') {
			$data['gravatar'] = md5(strtolower(trim($email)));
		}
		if ($inreplyto) {
			$data['in_reply_to'] = $inreplyto;
		}
		if ($inreplyroot) {
			$data['in_reply_root'] = $inreplyroot;
		}

		// Insert into MariaDB wenotes table
		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$dbw->insert(
			'wenotes',
			array(
				'wen_id' => $data['id'],
				'wen_tag' => strtolower($params['tag']),
				'wen_page' => isset($params['page']) ? $params['page'] : null,
				'wen_timestamp' => $data['we_timestamp'],
				'wen_deleted' => 0,
				'wen_doc' => json_encode( $data )
			),
			__METHOD__
		);

		// Insert all tags into wenotes_tags
		foreach ( $tags as $t ) {
			$dbw->insert(
				'wenotes_tags',
				array(
					'wet_id' => $data['id'],
					'wet_tag' => $t
				),
				__METHOD__
			);
		}

		$result = $this->getResult();
		$result->addValue('post', $this->getModuleName(), true);
		// pass through the language value
		if (isset($params['wenlang'])) {
			error_log('setting value for wenlang '.$params['wenlang']);
			$result->addValue('wenlang', $params['wenlang'], true);
		} else {
			error_log('no value for wenlang...');
		}
	}

	/**
	 * Work out whether this request reads notes ('get') or changes them
	 * ('post' or 'delete'). An id means delete; ids/before/after, or a tag
	 * without text, mean get; otherwise the mode parameter (default post).
	 *
	 * Reads the raw request rather than extractRequestParams(), because
	 * needsToken() is called while the parameter list itself is being built.
	 */
	private function getRequestMode() {
		$main = $this->getMain();
		if ( $main->getVal( 'id' ) ) {
			return 'delete';
		}
		if ( $main->getCheck( 'ids' ) || $main->getCheck( 'before' ) || $main->getCheck( 'after' )
			|| ( $main->getCheck( 'tag' ) && !$main->getCheck( 'text' ) )
		) {
			return 'get';
		}
		$mode = $main->getVal( 'mode', 'post' );
		return in_array( $mode, array( 'post', 'delete', 'get' ), true ) ? $mode : 'post';
	}

	/**
	 * Posting and deleting notes need a CSRF token and a POST request,
	 * so another site cannot make a logged-in user's browser do either.
	 */
	public function needsToken() {
		return $this->getRequestMode() === 'get' ? false : 'csrf';
	}

	public function mustBePosted() {
		return $this->getRequestMode() !== 'get';
	}

	public function isWriteMode() {
		return $this->getRequestMode() !== 'get';
	}

	public function getAllowedParams() {
		return array (
			'tag' => null,
			'text' => null,
			'reply' => null,
			'root' => null,
			'id' => null,
			'mode' => array(
				ApiBase::PARAM_TYPE => array( 'post', 'delete', 'get' ),
				ApiBase::PARAM_DFLT => 'post',
			),
			'before' => null,
			'after' => null,
			'limit' => array(
				ApiBase::PARAM_TYPE => 'integer',
				ApiBase::PARAM_DFLT => 20,
			),
			'ids' => null,
			'page' => null,
			'wenlang' => null,
		);
	}

	public function getParamDescription() {
		return array (
			'tag' => 'tag to apply to posting or filter query by',
			'text' => 'text to be posted',
			'reply' => 'id of message this is a reply to',
			'root' => 'root of thread',
			'id' => 'id of existing item (only for delete/edit)',
			'mode' => 'API mode: post (write a note), delete (remove a note), or get (query notes)',
			'before' => 'only return notes before this timestamp',
			'after' => 'only return notes after this timestamp',
			'limit' => 'maximum number of notes to return',
			'ids' => 'comma-separated list of note IDs to fetch',
			'page' => 'page ID to filter query by',
		);
	}

	public function getDescription() {
		return 'allow posting, deleting, or querying a WEnote for users';
	}

	protected function getExamples() {
		return array (
			'api.php?action=wenotes&tag=wikieducator&text=First%20post',
			'api.php?action=wenotes&mode=get&tag=wikieducator&limit=5',
		);
	}

}
