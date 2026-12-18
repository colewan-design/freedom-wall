async function request(path, { method = 'GET', body, isForm = false } = {}) {
  const res = await window.axios.request({
    url: path,
    method,
    data: isForm ? body : body,
    headers: isForm ? { 'Content-Type': 'multipart/form-data' } : undefined,
    validateStatus: () => true,
  });

  if (res.status >= 400) {
    // Validation failures come back as { message, errors } rather than { error }.
    throw new Error(res.data?.error || res.data?.message || `Request failed (${res.status})`);
  }
  return res.data;
}

export const adminApi = {
  getPending: (page = 1, limit = 8) =>
    request(`/admin/submissions?status=pending&page=${page}&limit=${limit}`),

  getApproved: (page = 1, limit = 8) =>
    request(`/admin/submissions?status=approved&page=${page}&limit=${limit}`),

  getStats: () => request('/admin/stats'),

  getVisits: () => request('/admin/visits'),

  getAppReleases: () => request('/admin/app-releases'),

  approve: (id, content) =>
    request(`/admin/submissions/${id}/approve`, { method: 'POST', body: { content } }),

  approveAll: (edits = {}) =>
    request('/admin/submissions/approve-all', { method: 'POST', body: { edits } }),

  reject: (id, reason = 'other') =>
    request(`/admin/submissions/${id}/reject`, { method: 'POST', body: { reason } }),

  getThreadReports: (limit = 10) => request(`/admin/thread-reports?limit=${limit}`),

  hideThread: (id) => request(`/admin/threads/${id}/hide`, { method: 'POST' }),

  restoreThread: (id) => request(`/admin/threads/${id}/restore`, { method: 'POST' }),

  hideThreadReply: (id) => request(`/admin/thread-replies/${id}/hide`, { method: 'POST' }),

  restoreThreadReply: (id) => request(`/admin/thread-replies/${id}/restore`, { method: 'POST' }),

  dismissThreadReport: (id) => request(`/admin/thread-reports/${id}/resolve`, { method: 'POST' }),

  getModeratorPhones: () => request('/admin/moderator-phones'),

  createModeratorCode: () => request('/admin/moderator-phones/code', { method: 'POST' }),

  removeModeratorPhone: (id) => request(`/admin/moderator-phones/${id}`, { method: 'DELETE' }),

  getChatReports: (limit = 10) => request(`/admin/chat-reports?limit=${limit}`),

  hideChatMessage: (id) => request(`/admin/chat-messages/${id}/hide`, { method: 'POST' }),

  // Lets the message stand (or puts a hidden one back); its reports close.
  restoreChatMessage: (id) => request(`/admin/chat-messages/${id}/restore`, { method: 'POST' }),

  getWallCommentReports: (limit = 10) => request(`/admin/wall-comment-reports?limit=${limit}`),

  hideWallComment: (id) => request(`/admin/wall-comments/${id}/hide`, { method: 'POST' }),

  // Lets the comment stand: releases a held one, keeps a reported one up.
  restoreWallComment: (id) => request(`/admin/wall-comments/${id}/restore`, { method: 'POST' }),

  // Reports against posts already on the wall (sent from the Android app).
  getWallPostReports: (limit = 10) => request(`/admin/wall-post-reports?limit=${limit}`),

  takeDownWallPost: (id) => request(`/admin/wall-posts/${id}/take-down`, { method: 'POST' }),

  keepWallPost: (id) => request(`/admin/wall-posts/${id}/keep`, { method: 'POST' }),

  getJobListings: (status = 'pending', page = 1, limit = 15) =>
    request(`/admin/jobs/listings?status=${status}&page=${page}&limit=${limit}`),

  approveJob: (id, edits = {}) => request(`/admin/jobs/listings/${id}/approve`, { method: 'POST', body: edits }),

  rejectJob: (id) => request(`/admin/jobs/listings/${id}/reject`, { method: 'POST' }),

  closeJob: (id) => request(`/admin/jobs/listings/${id}/close`, { method: 'POST' }),

  getJobSources: () => request('/admin/jobs/sources'),

  createJobSource: (body) => request('/admin/jobs/sources', { method: 'POST', body }),

  updateJobSource: (id, body) => request(`/admin/jobs/sources/${id}`, { method: 'PATCH', body }),

  deleteJobSource: (id) => request(`/admin/jobs/sources/${id}`, { method: 'DELETE' }),

  fetchJobSource: (id) => request(`/admin/jobs/sources/${id}/fetch`, { method: 'POST' }),
};
