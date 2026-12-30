<?php

use App\Facades\Repositories\TreeRepositoryFacade;
use App\Facades\Services\AlgorithmServiceFacade;
use App\Facades\Services\CampServiceFacade;
use App\Facades\Services\TopicServiceFacade;
use App\Services\TreeService;

/**
 * The "Ignore AI agent scores" tree is stored next to the default tree on the same document.
 * Rebuilding the default tree must not leave an outdated copy of the other one behind.
 */
class TreeServiceStaleVariantTest extends TestCase
{
    /** Saved documents, keyed the way updateOrCreate finds them. */
    private $documents = [];

    /** Camps the (mocked) database currently holds under the topic. */
    private $camps = [];

    protected function setUp(): void
    {
        parent::setUp();

        AlgorithmServiceFacade::shouldReceive('getCacheAlgorithms')
            ->andReturn(['blind_popularity', 'mind_experts']);
        TopicServiceFacade::shouldReceive('getTopicAuthor')->andReturn(1);
        TopicServiceFacade::shouldReceive('getLiveTopic')->andReturn((object) ['namespace_id' => 1]);
        TopicServiceFacade::shouldReceive('getReviewTopic')->andReturn((object) ['namespace_id' => 1]);
        CampServiceFacade::shouldReceive('prepareCampTree')->andReturnUsing(function () {
            return [1 => [
                'topic_id' => 1500,
                'title' => 'Topic',
                'score' => 1,
                'full_score' => 1,
                'children' => $this->camps,
            ]];
        });
        // Same merge behaviour as Tree::updateOrCreate: only the given fields change.
        TreeRepositoryFacade::shouldReceive('upsertTree')->andReturnUsing(function ($fields, $conditions) {
            $key = json_encode($conditions);
            $this->documents[$key] = array_merge($this->documents[$key] ?? $conditions, $fields);

            return $this->documents[$key];
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testRebuildAfterNewCampDropsOutdatedIgnoreAiAgentsTree()
    {
        $service = new TreeService();
        $now = time();

        $this->camps = [2 => ['camp_id' => 2]];
        $service->upsertTree(1500, 'blind_popularity', $now, 1);
        $service->upsertTree(1500, 'blind_popularity', $now, 1, [], true);

        // A camp is created, and the rebuild job runs on the same day.
        $this->camps[6] = ['camp_id' => 6];
        $service->upsertTree(1500, 'blind_popularity', $now, 1);

        $this->assertCount(2, $this->documents, 'one document per algorithm');
        foreach ($this->documents as $document) {
            $this->assertArrayHasKey(6, $document['tree_structure'][1]['children']);
            // Empty means TreeController@find recomputes it on the next read.
            $this->assertEmpty($document['tree_structure_excl_bots']);
            $this->assertNull($document['topic_score_excl_bots']);
            $this->assertNull($document['topic_full_score_excl_bots']);
        }
    }

    public function testBuildingIgnoreAiAgentsTreeKeepsTheDefaultTree()
    {
        $service = new TreeService();
        $now = time();

        $this->camps = [2 => ['camp_id' => 2]];
        $service->upsertTree(1500, 'blind_popularity', $now, 1);
        $service->upsertTree(1500, 'blind_popularity', $now, 1, [], true);

        foreach ($this->documents as $document) {
            $this->assertArrayHasKey(2, $document['tree_structure'][1]['children']);
            $this->assertArrayHasKey(2, $document['tree_structure_excl_bots'][1]['children']);
            $this->assertSame(1500, $document['topic_id']);
        }
    }
}
