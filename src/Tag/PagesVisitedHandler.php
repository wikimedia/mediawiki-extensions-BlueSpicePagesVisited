<?php

namespace BlueSpice\PagesVisited\Tag;

use BlueSpice\PagesVisited\Data\Store;
use BlueSpice\WhoIsOnline\Data\Record;
use BsStringHelper;
use MediaWiki\Context\RequestContext;
use MediaWiki\Html\Html;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserIdentity;
use MWStake\MediaWiki\Component\DataStore\FieldType;
use MWStake\MediaWiki\Component\DataStore\Filter;
use MWStake\MediaWiki\Component\DataStore\Filter\ListValue;
use MWStake\MediaWiki\Component\DataStore\Filter\NumericValue;
use MWStake\MediaWiki\Component\DataStore\Filter\StringValue;
use MWStake\MediaWiki\Component\DataStore\ReaderParams;
use MWStake\MediaWiki\Component\DataStore\Sort;
use MWStake\MediaWiki\Component\GenericTagHandler\ITagHandler;
use Wikimedia\HtmlArmor\HtmlArmor;
use Wikimedia\Rdbms\IConnectionProvider;

class PagesVisitedHandler implements ITagHandler {

	/**
	 * @param TitleFactory $titleFactory
	 * @param LinkRenderer $linkRenderer
	 * @param ActorNormalization $actorNormalization
	 * @param IConnectionProvider $connectionProvider
	 */
	public function __construct(
		private readonly TitleFactory $titleFactory,
		private readonly LinkRenderer $linkRenderer,
		private readonly ActorNormalization $actorNormalization,
		private readonly IConnectionProvider $connectionProvider
	) {
	}

	/**
	 * @inheritDoc
	 */
	public function getRenderedContent( string $input, array $params, Parser $parser, PPFrame $frame ): string {
		$parser->getOutput()->updateCacheExpiry( 0 );

		$context = RequestContext::getMain();
		$user = $context->getUser();
		if ( !$user->isRegistered() ) {
			return $context->msg( 'bs-pagesvisited-label-anon-user' )->text();
		}

		$readerParams = new ReaderParams( $this->makeParams( $params, $user ) );
		$recordSet = ( new Store() )->getReader()->read( $readerParams );
		$maxTitleLength = $params['maxtitlelength'];

		$out = Html::openElement( 'ul' );
		if ( $recordSet->getTotal() > 0 ) {
			foreach ( $recordSet->getRecords() as $record ) {
				$title = $this->titleFactory->makeTitleSafe(
					(int)$record->get( Record::PAGE_NAMESPACE ),
					$record->get( Record::PAGE_TITLE )
				);

				if ( !$title ) {
					continue;
				}
				$display = null;
				if ( $maxTitleLength > 0 ) {
					$display = new HtmlArmor( BsStringHelper::shorten( $title->getPrefixedText(), [
						'max-length' => $maxTitleLength,
						'position' => 'middle'
					] ) );
				}
				$out .= Html::openElement( 'li' );
				$out .= $this->linkRenderer->makeLink( $title, $display );
				$out .= Html::closeElement( 'li' );
			}
		}
		$out .= Html::closeElement( 'ul' );
		return $out;
	}

	/**
	 * @param array $params
	 * @param UserIdentity $userIdentity
	 * @return array
	 */
	protected function makeParams( array $params, UserIdentity $userIdentity ) {
		// Users without an actor cannot have visited pages; -1 never matches
		$actorId = $this->actorNormalization->findActorId(
			$userIdentity,
			$this->connectionProvider->getReplicaDatabase()
		) ?? -1;
		$paramsForQuery = [
			ReaderParams::PARAM_LIMIT => $params['count'] ?? ReaderParams::LIMIT_INFINITE,
			ReaderParams::PARAM_FILTER => [ [
				Filter::KEY_COMPARISON => StringValue::COMPARISON_EQUALS,
				Filter::KEY_PROPERTY => Record::ACTION,
				Filter::KEY_VALUE => 'view',
				Filter::KEY_TYPE => FieldType::STRING
			], [ Filter::KEY_COMPARISON => NumericValue::COMPARISON_EQUALS,
				Filter::KEY_PROPERTY => Record::ACTOR,
				Filter::KEY_VALUE => $actorId,
				Filter::KEY_TYPE => 'numeric'
			] ]
		];
		if ( !empty( $params['namespaces'] ) ) {
			$paramsForQuery[ReaderParams::PARAM_FILTER][] = [
				Filter::KEY_COMPARISON => ListValue::COMPARISON_EQUALS,
				Filter::KEY_PROPERTY => Record::PAGE_NAMESPACE,
				Filter::KEY_VALUE => $params['namespaces'],
				Filter::KEY_TYPE => FieldType::LISTVALUE
			];
		}
		if ( ( $params['order'] ?? null ) === 'pagename' ) {
			$paramsForQuery[ReaderParams::PARAM_SORT][] = [
				'property' => Record::PAGE_TITLE,
				'direction' => Sort::ASCENDING,
			];
		}
		return $paramsForQuery;
	}
}
