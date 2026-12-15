<?php
/**
 * Integration tests for the AI Workspace model client.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace
 */

namespace WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace;

use WP_UnitTestCase;
use WordPress\AI\Experiments\AI_Workspace\AI_Workspace;
use WordPress\AI\Experiments\AI_Workspace\Prompt_Model_Client;
use WordPress\AI\Experiments\AI_Workspace\Stream_Driver_Interface;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;

use function WordPress\AI\get_preferred_models_for_text_generation;

/**
 * Prompt_Model_Client test case.
 *
 * @since 1.6.0
 *
 * @covers \WordPress\AI\Experiments\AI_Workspace\Prompt_Model_Client
 */
class Prompt_Model_ClientTest extends WP_UnitTestCase {

	/**
	 * Returns a one-message conversation.
	 *
	 * @since 1.6.0
	 *
	 * @return list<\WordPress\AiClient\Messages\DTO\Message> The conversation.
	 */
	private function conversation(): array {
		return array( new Message( MessageRoleEnum::user(), array( new MessagePart( 'Hello' ) ) ) );
	}

	/**
	 * An injected driver that streams answers the round without a buffered request.
	 *
	 * @since 1.6.0
	 */
	public function test_injected_driver_answers_when_it_streams(): void {
		$client   = new Fallback_Recording_Model_Client( new Canned_Stream_Driver() );
		$received = array();

		$result = $client->generate(
			$this->conversation(),
			array(),
			'system',
			static function ( string $text ) use ( &$received ): void {
				$received[] = $text;
			}
		);

		$this->assertInstanceOf( Message::class, $result );
		$this->assertSame( 'streamed reply', $result->getParts()[0]->getText() );
		$this->assertFalse( $client->buffered_was_used );
		$this->assertSame( array( 'streamed reply' ), $received );
	}

	/**
	 * Without a text callback the driver is not consulted.
	 *
	 * @since 1.6.0
	 */
	public function test_injected_driver_is_skipped_without_a_text_callback(): void {
		$client = new Fallback_Recording_Model_Client( new Canned_Stream_Driver() );

		$result = $client->generate( $this->conversation(), array(), 'system' );

		$this->assertInstanceOf( Message::class, $result );
		$this->assertSame( 'buffered reply', $result->getParts()[0]->getText() );
		$this->assertTrue( $client->buffered_was_used );
	}

	/**
	 * Returns a two-turn conversation whose model reply carries a thought part.
	 *
	 * @since 1.6.0
	 *
	 * @param string|null $signature The thought part's signature, or null for none.
	 * @return list<\WordPress\AiClient\Messages\DTO\Message> The conversation.
	 */
	private function conversation_with_thought( ?string $signature ): array {
		return array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Suggest a series.' ) ) ),
			new Message(
				MessageRoleEnum::model(),
				array(
					new MessagePart( 'Private reasoning.', MessagePartChannelEnum::thought(), $signature ),
					new MessagePart( 'Here is a series.' ),
				)
			),
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Draft it' ) ) ),
		);
	}

	/**
	 * Returns the thought parts in a conversation.
	 *
	 * @since 1.6.0
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages The conversation.
	 * @return list<\WordPress\AiClient\Messages\DTO\MessagePart> The thought parts.
	 */
	private function thought_parts( array $messages ): array {
		$thoughts = array();

		foreach ( $messages as $message ) {
			foreach ( $message->getParts() as $part ) {
				if ( ! $part->getChannel()->isThought() ) {
					continue;
				}

				$thoughts[] = $part;
			}
		}

		return $thoughts;
	}

	/**
	 * Returns thought signatures that count as no signature.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: string|null}> The signatures.
	 */
	public function data_missing_signatures(): array {
		return array(
			'no signature'    => array( null ),
			'empty signature' => array( '' ),
		);
	}

	/**
	 * Drops an unsigned thought part from the replay, since Anthropic rejects unsigned thinking blocks.
	 *
	 * @dataProvider data_missing_signatures
	 *
	 * @since 1.6.0
	 *
	 * @param string|null $signature The thought part's signature.
	 */
	public function test_unsigned_thought_parts_are_not_replayed( ?string $signature ): void {
		$client = new Fallback_Recording_Model_Client();

		$client->generate( $this->conversation_with_thought( $signature ), array(), 'system' );

		$this->assertCount( 3, $client->sent, 'Every message with content should still be sent.' );
		$this->assertSame( array(), $this->thought_parts( $client->sent ) );
		$this->assertSame( 'Here is a series.', $client->sent[1]->getParts()[0]->getText() );
		$this->assertTrue( $client->sent[1]->getRole()->isModel() );
	}

	/**
	 * A signed thought part is replayed with its signature.
	 *
	 * @since 1.6.0
	 */
	public function test_signed_thought_parts_are_replayed_unchanged(): void {
		$client = new Fallback_Recording_Model_Client();

		$client->generate( $this->conversation_with_thought( 'signature-123' ), array(), 'system' );

		$thoughts = $this->thought_parts( $client->sent );
		$this->assertCount( 1, $thoughts );
		$this->assertSame( 'signature-123', $thoughts[0]->getThoughtSignature() );
		$this->assertSame( 'Private reasoning.', $thoughts[0]->getText() );
	}

	/**
	 * A model message that held only an unsigned thought is dropped rather than sent empty.
	 *
	 * @since 1.6.0
	 */
	public function test_a_model_message_left_empty_is_dropped(): void {
		$messages = array(
			new Message( MessageRoleEnum::user(), array( new MessagePart( 'Hello' ) ) ),
			new Message( MessageRoleEnum::model(), array( new MessagePart( 'Only thinking.', MessagePartChannelEnum::thought() ) ) ),
		);

		$kept = Prompt_Model_Client::without_unsigned_thoughts( $messages );

		$this->assertCount( 1, $kept );
		$this->assertTrue( $kept[0]->getRole()->isUser() );
	}

	/**
	 * Returns core timeouts and the timeout a round uses for each.
	 *
	 * @since 1.6.0
	 *
	 * @return array<string, array{0: float, 1: float}> The core timeout and the expected one.
	 */
	public function data_request_timeouts(): array {
		return array(
			'core default is raised'      => array( 30.0, Prompt_Model_Client::REQUEST_TIMEOUT ),
			'longer site timeout is kept' => array( 300.0, 300.0 ),
		);
	}

	/**
	 * Raises the timeout above core's 30 second default but keeps a longer one a site set.
	 *
	 * @dataProvider data_request_timeouts
	 *
	 * @since 1.6.0
	 *
	 * @param float $core_timeout The timeout core would use.
	 * @param float $expected     The timeout the round should use.
	 */
	public function test_a_round_only_ever_raises_the_timeout( float $core_timeout, float $expected ): void {
		$this->assertSame( $expected, Prompt_Model_Client::request_timeout( $core_timeout ) );
	}

	/**
	 * A round asks for more output tokens than the 4,096 a connector may default to.
	 *
	 * @since 1.6.0
	 */
	public function test_a_round_asks_for_enough_output_tokens(): void {
		$builder = new Recording_Prompt_Builder();
		$client  = new Builder_Exposing_Model_Client();

		$client->prepare( $builder, array( 'ai/search-content' ), 'system' );

		$this->assertSame(
			array(
				array( 'using_model_preference', get_preferred_models_for_text_generation() ),
				array( 'using_system_instruction', array( 'system' ) ),
				array( 'using_max_tokens', array( Prompt_Model_Client::MAX_OUTPUT_TOKENS ) ),
				array( 'using_abilities', array( 'ai/search-content' ) ),
			),
			$builder->calls
		);
	}

	/**
	 * Returns the builder calls that choose the model, in order.
	 *
	 * @since x.x.x
	 *
	 * @param \WordPress\AI\Tests\Integration\Includes\Experiments\AI_Workspace\Recording_Prompt_Builder $builder The builder.
	 * @return list<array{0: string, 1: array<int, mixed>}> The model calls.
	 */
	private function model_calls( Recording_Prompt_Builder $builder ): array {
		return array_values(
			array_filter(
				$builder->calls,
				static function ( array $call ): bool {
					return in_array( $call[0], array( 'using_model', 'using_provider', 'using_model_preference' ), true );
				}
			)
		);
	}

	/**
	 * Saves a developer-mode provider and model for the AI Workspace.
	 *
	 * @since x.x.x
	 *
	 * @param string $provider The provider ID.
	 * @param string $model    The model ID.
	 */
	private function save_workspace_model( string $provider, string $model ): void {
		update_option(
			'wpai_feature_' . AI_Workspace::get_id() . '_field_developer',
			array(
				'provider' => $provider,
				'model'    => $model,
			)
		);
	}

	/**
	 * A round prefers the plugin's preferred text models, not whatever the provider ranks first.
	 *
	 * @since x.x.x
	 */
	public function test_a_round_prefers_the_preferred_text_models(): void {
		$preferred = array( array( 'google', 'gemini-test-flash' ) );
		$filter    = static function () use ( $preferred ): array {
			return $preferred;
		};

		add_filter( 'wpai_preferred_text_models', $filter );

		$builder = new Recording_Prompt_Builder();
		( new Builder_Exposing_Model_Client() )->prepare( $builder, array(), 'system' );

		remove_filter( 'wpai_preferred_text_models', $filter );

		$this->assertSame(
			array( array( 'using_model_preference', $preferred ) ),
			$this->model_calls( $builder )
		);
	}

	/**
	 * A provider saved for the AI Workspace in developer mode is used.
	 *
	 * @since x.x.x
	 */
	public function test_a_round_uses_the_provider_saved_for_the_workspace(): void {
		$this->save_workspace_model( 'google', '' );

		$builder = new Recording_Prompt_Builder();
		( new Builder_Exposing_Model_Client() )->prepare( $builder, array(), 'system' );

		$this->assertSame(
			array(
				array( 'using_provider', array( 'google' ) ),
				array( 'using_model_preference', get_preferred_models_for_text_generation() ),
			),
			$this->model_calls( $builder )
		);
	}

	/**
	 * A saved model that can't be loaded still keeps the request on its saved provider.
	 *
	 * @since x.x.x
	 */
	public function test_a_round_keeps_the_saved_provider_when_the_saved_model_is_unavailable(): void {
		$this->save_workspace_model( 'deactivated-provider', 'some-model' );

		$builder = new Recording_Prompt_Builder();
		( new Builder_Exposing_Model_Client() )->prepare( $builder, array(), 'system' );

		$this->assertSame(
			array(
				array( 'using_provider', array( 'deactivated-provider' ) ),
				array( 'using_model_preference', get_preferred_models_for_text_generation() ),
			),
			$this->model_calls( $builder )
		);
	}

	/**
	 * The timeout raise is removed once the round's request is built.
	 *
	 * @since 1.6.0
	 */
	public function test_the_raise_does_not_outlive_the_round(): void {
		( new Prompt_Model_Client() )->generate( $this->conversation(), array(), 'system' );

		$this->assertFalse( has_filter( 'wp_ai_client_default_request_timeout', array( Prompt_Model_Client::class, 'request_timeout' ) ) );
	}
}

/**
 * A model client whose buffered reply is canned.
 *
 * @since 1.6.0
 */
class Fallback_Recording_Model_Client extends Prompt_Model_Client {

	/**
	 * Whether the buffered path ran.
	 *
	 * @var bool
	 */
	public $buffered_was_used = false;

	/**
	 * The conversation the buffered path received.
	 *
	 * @var list<\WordPress\AiClient\Messages\DTO\Message>
	 */
	public $sent = array();

	/**
	 * {@inheritDoc}
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages           The conversation.
	 * @param list<string>                                   $ability_names      Declared abilities.
	 * @param string                                         $system_instruction The system instruction.
	 * @return \WordPress\AiClient\Messages\DTO\Message The reply.
	 */
	protected function generate_buffered( array $messages, array $ability_names, string $system_instruction ) {
		$this->buffered_was_used = true;
		$this->sent              = $messages;

		return new Message( MessageRoleEnum::model(), array( new MessagePart( 'buffered reply' ) ) );
	}
}

/**
 * A driver that streams a canned reply, standing in for a host that can stream.
 *
 * @since 1.6.0
 */
class Canned_Stream_Driver implements Stream_Driver_Interface {

	/**
	 * {@inheritDoc}
	 *
	 * @param list<\WordPress\AiClient\Messages\DTO\Message> $messages           The conversation.
	 * @param list<string>                                   $ability_names      Declared abilities.
	 * @param string                                         $system_instruction The system instruction.
	 * @param callable                                       $on_text            Text delta callback.
	 * @return \WordPress\AiClient\Messages\DTO\Message The streamed reply.
	 */
	public function stream( array $messages, array $ability_names, string $system_instruction, callable $on_text ): ?Message {
		$on_text( 'streamed reply' );

		return new Message( MessageRoleEnum::model(), array( new MessagePart( 'streamed reply' ) ) );
	}
}

/**
 * A prompt builder stand-in that records the settings applied to it.
 *
 * @since 1.6.0
 */
class Recording_Prompt_Builder {

	/**
	 * The calls made, as method name and arguments.
	 *
	 * @var list<array{0: string, 1: array<int, mixed>}>
	 */
	public $calls = array();

	/**
	 * Records a builder call.
	 *
	 * @param string            $name      The method.
	 * @param array<int, mixed> $arguments The arguments.
	 * @return self The builder.
	 */
	public function __call( string $name, array $arguments ): self {
		$this->calls[] = array( $name, $arguments );

		return $this;
	}
}

/**
 * Exposes the client's builder setup to the test.
 *
 * @since 1.6.0
 */
class Builder_Exposing_Model_Client extends Prompt_Model_Client {

	/**
	 * Applies a round's settings to a builder.
	 *
	 * @param object       $builder            The builder.
	 * @param list<string> $ability_names      The abilities.
	 * @param string       $system_instruction The system instruction.
	 * @return object The builder.
	 */
	public function prepare( $builder, array $ability_names, string $system_instruction ) {
		return $this->prepare_builder( $builder, $ability_names, $system_instruction );
	}
}
