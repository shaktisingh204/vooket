import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { repositories } from '@/shared/repositories';
import type { AreaVoteService, AreaVoteSummary, ZonePoint } from '@/shared/repositories/serviceAreas';
import { coordsKey } from '@/shared/utils/geo';
import { ApiError } from '@/shared/services/client';

/**
 * Votes for the customer's (unserved) area and the served-zone geometry for
 * the map. Voting updates the cached count in place; the backend allows one
 * vote per customer/device per area, so a repeat vote just reports it.
 */
export function useAreaVote(location: ZonePoint | null, service: AreaVoteService) {
  const qc = useQueryClient();
  const key = ['area-votes', coordsKey(location)];

  const votes = useQuery<AreaVoteSummary>({
    queryKey: key,
    queryFn: () => repositories.serviceAreas.getVotes(location!),
    enabled: !!location,
    staleTime: 60 * 1000,
  });

  const zones = useQuery({
    queryKey: ['served-zones'],
    queryFn: () => repositories.serviceAreas.getZones(),
    staleTime: 10 * 60 * 1000,
  });

  const vote = useMutation({
    mutationFn: () => repositories.serviceAreas.vote(location!, service),
    onSuccess: (result) => qc.setQueryData(key, result),
  });

  const error = vote.error instanceof ApiError || vote.error instanceof Error ? vote.error.message : null;

  return {
    summary: votes.data ?? null,
    loading: votes.isLoading,
    zones: zones.data ?? [],
    vote: () => vote.mutate(),
    voting: vote.isPending,
    voteError: error,
    hasVoted: !!(votes.data?.has_voted || vote.data?.has_voted),
  };
}
