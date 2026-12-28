<?php

namespace App\Services;

use App\Models\Competency;
use App\Models\CompetencyCriterion;
use App\Models\CompetencyObjective;
use App\Models\LearningDomain;
use App\Models\User;
use Illuminate\Support\Collection;

class CompetencyFrameworkService
{
    public function listDomains(User $user, array $filters = []): Collection
    {
        $query = LearningDomain::query()
            ->with(['subject:id,name,name_ar', 'level:id,name,name_ar', 'competencies.objectives', 'competencies.criteria'])
            ->orderBy('sort_order')
            ->orderBy('id');

        if (! $user->isSuperAdmin()) {
            $query->where(function ($q) use ($user) {
                $q->whereNull('institution_id');
                if ($user->institution_id !== null) {
                    $q->orWhere('institution_id', $user->institution_id);
                }
            });
        } elseif (! empty($filters['institution_id'])) {
            $query->where('institution_id', (int) $filters['institution_id']);
        }

        if (! empty($filters['subject_id'])) {
            $query->where('subject_id', (int) $filters['subject_id']);
        }
        if (! empty($filters['level_id'])) {
            $query->where('level_id', (int) $filters['level_id']);
        }
        if (empty($filters['include_inactive'])) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    public function createDomain(User $actor, array $data): LearningDomain
    {
        $institutionId = $actor->isSuperAdmin()
            ? ($data['institution_id'] ?? null)
            : $actor->institution_id;

        return LearningDomain::create([
            'institution_id' => $institutionId,
            'subject_id' => $data['subject_id'],
            'level_id' => $data['level_id'],
            'name' => $data['name'],
            'name_ar' => $data['name_ar'] ?? null,
            'description' => $data['description'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
        ])->load(['subject:id,name,name_ar', 'level:id,name,name_ar', 'competencies.objectives', 'competencies.criteria']);
    }

    public function updateDomain(LearningDomain $domain, array $data): LearningDomain
    {
        $domain->update($data);

        return $domain->refresh()->load(['subject:id,name,name_ar', 'level:id,name,name_ar', 'competencies.objectives', 'competencies.criteria']);
    }

    public function listCompetencies(User $user, array $filters = []): Collection
    {
        $query = Competency::query()
            ->with(['learningDomain.subject:id,name,name_ar', 'learningDomain.level:id,name,name_ar', 'objectives', 'criteria'])
            ->whereHas('learningDomain', function ($q) use ($user, $filters) {
                if (! $user->isSuperAdmin()) {
                    $q->where(function ($sub) use ($user) {
                        $sub->whereNull('institution_id');
                        if ($user->institution_id !== null) {
                            $sub->orWhere('institution_id', $user->institution_id);
                        }
                    });
                }
                if (! empty($filters['subject_id'])) {
                    $q->where('subject_id', (int) $filters['subject_id']);
                }
                if (! empty($filters['level_id'])) {
                    $q->where('level_id', (int) $filters['level_id']);
                }
            })
            ->orderBy('sort_order')
            ->orderBy('id');

        if (! empty($filters['learning_domain_id'])) {
            $query->where('learning_domain_id', (int) $filters['learning_domain_id']);
        }
        if (empty($filters['include_inactive'])) {
            $query->where('is_active', true);
        }

        return $query->get();
    }

    public function createCompetency(array $data): Competency
    {
        return Competency::create($data)->load(['learningDomain.subject:id,name,name_ar', 'learningDomain.level:id,name,name_ar', 'objectives', 'criteria']);
    }

    public function updateCompetency(Competency $competency, array $data): Competency
    {
        $competency->update($data);

        return $competency->refresh()->load(['learningDomain.subject:id,name,name_ar', 'learningDomain.level:id,name,name_ar', 'objectives', 'criteria']);
    }

    public function addObjective(Competency $competency, array $data): CompetencyObjective
    {
        return $competency->objectives()->create($data);
    }

    public function addCriterion(Competency $competency, array $data): CompetencyCriterion
    {
        return $competency->criteria()->create($data);
    }
}
