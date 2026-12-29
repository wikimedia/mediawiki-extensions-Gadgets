<?php

namespace MediaWiki\Extension\Gadgets;

use MediaWiki\Extension\Gadgets\Content\GadgetDefinitionContent;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\LinkTarget;
use MediaWiki\Title\Title;
use Wikimedia\ArrayUtils\ArrayUtils;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

/**
 * Gadgets repo powered by `MediaWiki:Gadgets/<id>.json` pages.
 *
 * Each gadget has its own gadget definition page, using GadgetDefinitionContent.
 */
class MediaWikiGadgetsJsonRepo extends GadgetRepo {
	public const DEF_PREFIX = 'Gadgets/';
	public const DEF_SUFFIX = '.json';

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly WANObjectCache $wanCache,
		private readonly RevisionLookup $revLookup,
	) {
	}

	/**
	 * Get a list of gadget ids from cache/database
	 *
	 * @return string[]
	 */
	public function getGadgetIds(): array {
		$fname = __METHOD__;
		$dbr = $this->dbProvider->getReplicaDatabase();
		$callback = static function () use ( $fname, $dbr ) {
			return $dbr->newSelectQueryBuilder()
				->select( 'page_title' )
				->from( 'page' )
				->where( [
					'page_namespace' => NS_MEDIAWIKI,
					'page_content_model' => 'GadgetDefinition',
					$dbr->expr(
						'page_title',
						IExpression::LIKE,
						new LikeValue( self::DEF_PREFIX, $dbr->anyString(), self::DEF_SUFFIX )
					)
				] )
				->caller( $fname )
				->fetchFieldValues();
		};

		$titles = $this->wanCache->buildGetWithSetCallback()
			->key( 'gadgets-jsonrepo-ids' )
			->keepForADay()
			// Bump when changing the database query
			->valueVersion( 2 )
			->invalidatedByKey( 'gadgets-jsonrepo-ids' )
			->longProcessCache()
			->allowStale( 30 )
			->callback( $callback )
			->fetch();

		$ids = [];
		foreach ( $titles as $title ) {
			$id = self::getGadgetId( $title );
			if ( $id !== '' ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * @inheritDoc
	 */
	public function handlePageUpdate( LinkTarget $target ): void {
		$gadgetId = self::getGadgetId( $target->getText() );
		if ( $gadgetId !== null ) {
			$this->purgeGadgetIdsList();
			$this->purgeGadgetEntry( $gadgetId );
		}
	}

	/**
	 * Purge the list of gadget ids when a page is deleted or if a new page is created
	 */
	public function purgeGadgetIdsList(): void {
		$this->wanCache->touchCheckKey( $this->wanCache->makeKey( 'gadgets-jsonrepo-ids' ) );
	}

	/**
	 * @param string $title Gadget definition page title
	 * @return ?string Gadget ID, or null if not a gadget definition page
	 */
	private static function getGadgetId( string $title ): ?string {
		if ( !str_starts_with( $title, self::DEF_PREFIX ) || !str_ends_with( $title, self::DEF_SUFFIX ) ) {
			return null;
		}
		return substr( $title, strlen( self::DEF_PREFIX ), -strlen( self::DEF_SUFFIX ) );
	}

	public static function isGadgetDefinitionTitle( LinkTarget $target ): bool {
		return $target->inNamespace( NS_MEDIAWIKI ) && self::getGadgetId( $target->getText() ) !== null;
	}

	/**
	 * @inheritDoc
	 */
	public function getGadgetDefinitionTitle( string $id ): ?Title {
		return Title::makeTitleSafe( NS_MEDIAWIKI, self::DEF_PREFIX . $id . self::DEF_SUFFIX );
	}

	/**
	 * @inheritDoc
	 */
	public function getGadgetById( string $id ): ?Gadget {
		$callback = function ( $old, &$ttl ) use ( $id ) {
			$title = $this->getGadgetDefinitionTitle( $id );
			if ( !$title ) {
				$ttl = WANObjectCache::TTL_UNCACHEABLE;
				return null;
			}

			$revRecord = $this->revLookup->getRevisionByTitle( $title );
			if ( !$revRecord ) {
				$ttl = WANObjectCache::TTL_UNCACHEABLE;
				return null;
			}

			$content = $revRecord->getContent( SlotRecord::MAIN );
			if ( !$content instanceof GadgetDefinitionContent ) {
				// Uhm...
				$ttl = WANObjectCache::TTL_UNCACHEABLE;
				return null;
			}

			$handler = $content->getContentHandler();
			'@phan-var \MediaWiki\Extension\Gadgets\Content\GadgetDefinitionContentHandler $handler';
			$data = ArrayUtils::arrayPlus2d( $content->getAssocArray(), $handler->getDefaultMetadata() );
			return Gadget::serializeDefinition( $id, $data );
		};

		$gadget = $this->wanCache->buildGetWithSetCallback()
			->key( 'gadgets-object', $id, Gadget::GADGET_CLASS_VERSION )
			->keepForADay()
			->invalidatedByKey( 'gadgets-object', $id, Gadget::GADGET_CLASS_VERSION )
			->shortProcessCache()
			->allowStale( 30 )
			->valueVersion( 2 )
			->callback( $callback )
			->fetch();

		return $gadget ? new Gadget( $gadget ) : null;
	}

	/**
	 * Update the cache for a specific Gadget whenever it is updated
	 *
	 * @param string $id
	 */
	public function purgeGadgetEntry( $id ) {
		$this->wanCache->touchCheckKey(
			$this->wanCache->makeKey( 'gadgets-object', $id, Gadget::GADGET_CLASS_VERSION )
		);
	}
}
