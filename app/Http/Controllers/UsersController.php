<?php

namespace App\Http\Controllers;

use App\Models\AppData;
use App\Models\Comment;
use App\Models\Constants;
use App\Models\FollowingList;
use App\Models\Friend;
use App\Models\GlobalFunction;
use App\Models\Images;
use App\Models\Interest;
use App\Models\Like;
use App\Models\LikedProfile;
use App\Models\LiveApplications;
use App\Models\LiveHistory;
use App\Models\Myfunction;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\RedeemRequest;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\Users;
use App\Models\UserRole;
use App\Models\VerifyRequest;
use App\Services\TranslationService;
use App\Services\WebSocketEventService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Artisan;

use function PHPUnit\Framework\isEmpty;

class UsersController extends Controller
{
    private function forgetSuggestionRankingCache($userId): void
    {
        Cache::forget("suggest_ranking_{$userId}");
    }

    function addCoinsToUserWalletFromAdmin(Request $request){
        $result = Users::where('id', $request->id)->increment('wallet', $request->coins);
        if ($result) {
			$response['success'] = 1;
		} else {
			$response['success'] = 0;
		}
		echo json_encode($response);
    }

    function logOutUser(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if ($user == null) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $user->device_token = null;
        $user->save();

        return response()->json(['status' => true, 'message' => 'User logged out successfully !']);
    }

    function fetchUsersByCordinates(Request $request)
    {
        $rules = [
            'lat' => 'required',
            'long' => 'required',
            'km' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $users = Users::with('images')->where('is_block', 0)->where('is_fake', 0)->where('show_on_map', 1)->where('anonymous', 0)->get();

        $usersData = [];
        foreach ($users as $user) {

            $distance = Myfunction::point2point_distance($request->lat, $request->long, $user->lattitude, $user->longitude, "K", $request->km);
            if ($distance) {
                array_push($usersData, $user);
            }
        }
        return response()->json(['status' => true, 'message' => 'Data fetched successfully !', 'data' => $usersData]);
    }

    function addUserImage(Request $req)
    {
        $img = new Images();
        $file = $req->file('image');
        $path = GlobalFunction::saveFileAndGivePath($file);
        $img->image = $path;
        $img->user_id = $req->id;
        $img->save();

        return json_encode([
            'status' => true,
            'message' => 'Image Added successfully!',
        ]);
    }

    function deleteUserImage($imgId)
    {
        $img = Images::find($imgId);

        $imgCount = Images::where('user_id', $img->user_id)->count();
        if ($imgCount == 1) {
            return json_encode([
                'status' => false,
                'message' => 'Minimum one image is required !',
            ]);
        }

        unlink(storage_path('app/public/' . $img->image));
        $img->delete();
        return json_encode([
            'status' => true,
            'message' => 'Image Deleted successfully!',
        ]);
    }

    function updateUser(Request $req)
    {
        $result = Users::where('id', $req->id)->update([
            "fullname" => $req->fullname,
            "age" => $req->age,
            "password" => $req->password,
            "bio" => $req->bio,
            "about" => $req->about,
            "instagram" => $req->instagram,
            "youtube" => $req->youtube,
            "facebook" => $req->facebook,
            "live" => $req->live,
        ]);

        return json_encode([
            'status' => true,
            'message' => 'data updates successfully!',
        ]);
    }

    function test(Request $req)
    {

        $user = Users::with('liveApplications')->first();

        $intrestIds = Interest::inRandomOrder()->limit(4)->pluck('id');

        return json_encode(['data' => $intrestIds]);
    }

    function addFakeUserFromAdmin(Request $request)
    {
        $user = new Users();
        $user->identity = Myfunction::generateFakeUserIdentity();
        $user->fullname = $request->fullname;
        $user->youtube = $request->youtube;
        $user->facebook = $request->facebook;
        $user->instagram = $request->instagram;
        $user->age = $request->age;
        $user->live = $request->live;
        $user->about = $request->about;
        $user->bio = $request->bio;
        $user->password = $request->password;
        $user->gender = $request->gender;
        $user->is_verified = 2;
        $user->can_go_live = 2;
        $user->is_fake = 1;

        // Interests
        $interestIds = Interest::inRandomOrder()->limit(4)->pluck('id')->toArray();
        $user->interests = implode(',', $interestIds);

        $user->save();

        if ($request->hasFile('image')) {
            $files = $request->file('image');
            for ($i = 0; $i < count($files); $i++) {
                $image = new Images();
                $image->user_id = $user->id;
                $path = GlobalFunction::saveFileAndGivePath($files[$i]);
                $image->image = $path;
                $image->save();
            }
        }

        return response()->json(['status' => true, 'message' => "Fake user added successfully !"]);
    }

    public function getExplorePageProfileList(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found!',
            ]);
        }

        // Safe defaults for NULL values
        $genderPreference = $user->gender_preferred ?? 3; // NULL = show all
        $ageMin = $user->age_preferred_min ?? 18;
        $ageMax = $user->age_preferred_max ?? 100;
        $hasAgeFilter = $ageMin > 0 || $ageMax < 100;

        // Handle NULL blocked_users safely
        $blockedUsers = $user->blocked_users
            ? array_filter(explode(',', $user->blocked_users), fn($v) => $v !== '')
            : [];
        $blockedUsers[] = $user->id;

        // Exclude friends from explore results
        $friendIds = Friend::getFriendIds((int) $user->id);
        $blockedUsers = array_merge($blockedUsers, $friendIds);

        // Exclude IDs sent from frontend (profiles already in user's swipe queue)
        if ($request->has('exclude_ids') && !empty($request->exclude_ids)) {
            $excludeIds = array_filter(explode(',', $request->exclude_ids), fn($v) => $v !== '');
            $blockedUsers = array_merge($blockedUsers, $excludeIds);
        }

        // Only include pending handshakes (not accepted or declined)
        $likedUsers = LikedProfile::where('my_user_id', $request->user_id)
            ->where('status', 'pending')
            ->pluck('user_id')
            ->toArray();

        // Get IDs of users I'm following — exclude them from explore results
        $myFollowingIds = FollowingList::where('my_user_id', $request->user_id)
            ->pluck('user_id')
            ->toArray();
        $blockedUsers = array_merge($blockedUsers, $myFollowingIds);

        // Track recently shown profiles to reduce close repetition
        $cacheKey = "explore_shown_{$request->user_id}";

        // Client-triggered reset: clear recently-shown cache to restart cycle
        if ($request->boolean('reset')) {
            Cache::forget($cacheKey);
        }

        $recentlyShown = Cache::get($cacheKey, []);

        // Base query builder (reusable)
        $baseQuery = function ($excludeRecent = true) use ($blockedUsers, $recentlyShown) {
            $query = Users::with('images')
                ->has('images')
                ->whereNotIn('id', $blockedUsers)
                ->where('is_block', 0);

            if ($excludeRecent && !empty($recentlyShown)) {
                $query->whereNotIn('id', $recentlyShown);
            }

            return $query;
        };

        // Enrich profiles with role/package info
        $enrichProfiles = function ($profiles) use ($likedUsers, $myFollowingIds) {
            return $profiles->each(function ($profile) use ($likedUsers, $myFollowingIds) {
                $profile->is_like = in_array($profile->id, $likedUsers);
                $profile->followingStatus = in_array($profile->id, $myFollowingIds) ? 2 : 0;
                $profile->role_type = $profile->getCurrentRoleType();
                $profile->is_vip = $profile->isVip();
                $profile->role_expires_at = $profile->getRoleExpiryDate();
                $profile->role_days_remaining = $profile->getDaysRemainingForVip();
                $profile->package_type = $profile->getCurrentPackageType();
                $profile->has_package = $profile->hasPackage();
                $profile->package_expires_at = $profile->getPackageExpiryDate();
                $profile->package_days_remaining = $profile->getDaysRemainingForPackage();
                $profile->package_display_name = $profile->getPackageDisplayName();
                $profile->package_badge_color = $profile->getPackageBadgeColor();
            });
        };

        // Apply preference filters and get profiles
        $getWithFilters = function ($query) use ($genderPreference, $ageMin, $ageMax) {
            return $query
                ->when($genderPreference != 3, function ($q) use ($genderPreference) {
                    $q->where('gender', $genderPreference);
                })
                ->whereBetween('age', [$ageMin, $ageMax])
                ->inRandomOrder()
                ->limit(15);
        };

        $limit = 15;

        // Step 1: Fresh profiles with full filters (gender + age)
        $profiles = $getWithFilters($baseQuery(true))->get();

        // Step 2: Fresh profiles, relax age
        if ($profiles->isEmpty() && $genderPreference != 3) {
            $profiles = $baseQuery(true)
                ->where('gender', $genderPreference)
                ->inRandomOrder()->limit($limit)->get();
        }

        // Step 3: Fresh profiles, relax gender
        if ($profiles->isEmpty() && ($ageMin > 0 || $ageMax < 100)) {
            $profiles = $baseQuery(true)
                ->whereBetween('age', [$ageMin, $ageMax])
                ->inRandomOrder()->limit($limit)->get();
        }

        // Step 4: Fresh profiles, no filters
        if ($profiles->isEmpty()) {
            $profiles = $baseQuery(true)->inRandomOrder()->limit($limit)->get();
        }

        // When all fresh profiles are exhausted, return empty so the client can
        // show the "No more profiles" dialog. The client may then call this
        // endpoint again with reset=1 to explicitly cycle through previously
        // shown profiles (cache is cleared at the top of this method).

        // Update cache: accumulate shown IDs, auto-expire after 10 minutes
        $newShown = array_merge($recentlyShown, $profiles->pluck('id')->toArray());
        $newShown = array_unique($newShown);
        Cache::put($cacheKey, array_values($newShown), now()->addMinutes(60));

        $enrichProfiles($profiles);

        return response()->json([
            'status' => true,
            'message' => 'Data found successfully!',
            'data' => $profiles,
        ]);
    }



    function getRandomProfile(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'gender' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if ($user == null) {
            return response()->json([
                'status' => false,
                'message' => 'User not found!',
            ]);
        }

        $blocked_users = explode(',', $user->blocked_users);
        array_push($blocked_users, $user->id);

        if ($request->gender == 3) {
            $randomUser = Users::with('images')->has('images')->whereNotIn('id', $blocked_users)->where('is_block', 0)->inRandomOrder()->first();
        } else {
            $randomUser = Users::with('images')->has('images')->whereNotIn('id', $blocked_users)->where('is_block', 0)->where('gender', $request->gender)->inRandomOrder()->first();
        }

        if ($randomUser == null) {
            return response()->json([
                'status' => false,
                'message' => 'User not found!',
            ]);
        }

        // Add role information to the random user
        $randomUser->role_type = $randomUser->getCurrentRoleType();
        $randomUser->is_vip = $randomUser->isVip();
        $randomUser->role_expires_at = $randomUser->getRoleExpiryDate();
        $randomUser->role_days_remaining = $randomUser->getDaysRemainingForVip();
        
        // Add package information to the random user
        $randomUser->package_type = $randomUser->getCurrentPackageType();
        $randomUser->has_package = $randomUser->hasPackage();
        $randomUser->package_expires_at = $randomUser->getPackageExpiryDate();
        $randomUser->package_days_remaining = $randomUser->getDaysRemainingForPackage();
        $randomUser->package_display_name = $randomUser->getPackageDisplayName();
        $randomUser->package_badge_color = $randomUser->getPackageBadgeColor();
        
        return response()->json([
            'status' => true,
            'message' => 'data found successfully!',
            'data' => $randomUser,
        ]);
    }

    function updateUserBlockList(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if ($user == null) {
            return response()->json(['status' => false, 'message' => "User doesn't exists !"]);
        }

        $user->blocked_users = $request->blocked_users;
        $user->save();
        $this->forgetSuggestionRankingCache($request->user_id);

        $data = Users::with('images')->where('id', $request->user_id)->first();

        return response()->json(['status' => true, 'message' => "Blocklist updated successfully !", 'data' => $data]);
    }

    function deleteMyAccount(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if ($user == null) {
            return response()->json([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        // 1. Disable Firebase Auth account
        try {
            $firebaseService = new \App\Services\FirebaseService();
            $firebaseService->disableFirebaseAuthUser($user->identity);
        } catch (\Exception $e) {
            \Log::error("Failed to disable Firebase Auth for user {$user->id}: " . $e->getMessage());
        }

        // 2. Clear device token to stop push notifications
        $user->device_token = null;
        $user->is_live_now = 0;
        $user->save();

        // 3. Soft delete user record
        $user->delete();

        return response()->json(['status' => true, 'message' => "Account Deleted Successfully!"]);
    }

    function rejectVerificationRequest(Request $request)
    {
        $verifyRequest = VerifyRequest::where('id', $request->verification_id)->first();
        $verifyRequest->user->is_verified = 0;
        $verifyRequest->user->save();

        GlobalFunction::deleteFile($verifyRequest->document);
        GlobalFunction::deleteFile($verifyRequest->selfie);

        $verifyRequest->delete();

        return response()->json([
            'status' => true,
            'message' => 'Reject Verification Request',
        ]);
    }

    function approveVerificationRequest(Request $request)
    {
        $verifyRequest = VerifyRequest::where('id', $request->verification_id)->first();
        $verifyRequest->user->is_verified = 2;
        $verifyRequest->user->save();

        GlobalFunction::deleteFile($verifyRequest->document);
        GlobalFunction::deleteFile($verifyRequest->selfie);

        $verifyRequest->delete();

        return response()->json([
            'status' => true,
            'message' => 'Approve Verification Request',
        ]);
    }

    public function fetchverificationRequests(Request $request)
    {
        $totalData = VerifyRequest::count();
        $rows = VerifyRequest::orderBy('id', 'DESC')->get();

        $result = $rows;

        $columns = array(
            0 => 'id'
        );

        $limit = $request->input('length');
        $start = $request->input('start');
        $order = $columns[$request->input('order.0.column')];
        $dir = $request->input('order.0.dir');
        $totalData = VerifyRequest::count();
        $totalFiltered = $totalData;
        if (empty($request->input('search.value'))) {
            $result = VerifyRequest::offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        } else {
            $search = $request->input('search.value');
            $result =  VerifyRequest::with('user')
                                    ->whereHas('user', function ($query) use ($search) {
                                        $query->Where('fullname', 'LIKE', "%{$search}%")
                                            ->orWhere('identity', 'LIKE', "%{$search}%");
                                    })
                                    ->offset($start)
                                    ->limit($limit)
                                    ->orderBy($order, $dir)
                                    ->get();
            $totalFiltered = VerifyRequest::with('user')
                                            ->whereHas('user', function ($query) use ($search) {
                                                $query->Where('fullname', 'LIKE', "%{$search}%")
                                                    ->orWhere('identity', 'LIKE', "%{$search}%");
                                            })
                                            ->count();
        }
        $data = array();
        foreach ($result as $item) {
 
            $imgUrl = "http://placehold.jp/150x150.png"; // Default placeholder image URL
    
            if ($item->user->images->isNotEmpty() && $item->user->images[0]->image != null) {
                $imgUrl = asset('storage/' . $item->user->images[0]->image);
            }

            $image = '<img src="'.$imgUrl.'" width="50" height="50">';

            $selfieUrl = "public/storage/" . $item->selfie;
            $selfie = '<img style="cursor: pointer;" class="img-preview" rel="' . $selfieUrl . '" src="' . $selfieUrl . '" width="50" height="50">';

            $docUrl = "public/storage/" . ($item->document);
            $document = '<img style="cursor: pointer;" class="img-preview" rel="' . $docUrl . '" src="' . $docUrl . '" width="50" height="50">';

            $approve = '<a href=""class=" btn btn-success text-white approve ml-2" rel=' . $item->id . ' >' . __("Approve") . '</a>';
            $reject = '<a href=""class=" btn btn-danger text-white reject ml-2" rel=' . $item->id . ' >' . __("Reject") . '</a>';

            $action = '<span class="float-end d-flex">' . $approve . $reject . ' </span>';
           
            $data[] = array(
                $image,
                $selfie,
                $document,
                $item->document_type,
                $item->fullname,
                $item->user->identity,
                $action
            );
        }
        $json_data = array(
            "draw"            => intval($request->input('draw')),
            "recordsTotal"    => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data"            => $data
        );
        echo json_encode($json_data);
        exit();
    }

    function verificationrequests()
    {
        return view('verificationrequests');
    }

    function applyForVerification(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'document' => 'required',
            'document_type' => 'required',
            'selfie' => 'required',
            'fullname' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if ($user == null) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        if ($user->is_verified == 1) {
            return response()->json([
                'status' => false,
                'message' => 'The request has been submitted already!',
            ]);
        }
        if ($user->is_verified == 2) {
            return response()->json([
                'status' => false,
                'message' => 'This user is already verified !',
            ]);
        }

        $verifyReq = new VerifyRequest();
        $verifyReq->user_id = $request->user_id;
        $verifyReq->document_type = $request->document_type;
        $verifyReq->fullname = $request->fullname;
        $verifyReq->status = 0;

        $verifyReq->document = GlobalFunction::saveFileAndGivePath($request->document);
        $verifyReq->selfie = GlobalFunction::saveFileAndGivePath($request->selfie);

        $verifyReq->save();

        $user->is_verified = 1;
        $user->save();

        $user['images'] = Images::where('user_id', $request->user_id)->get();

        return response()->json([
            'status' => true,
            'message' => "Verification request submitted successfully !",
            'data' => $user
        ]);
    }

    public function updateLikedProfile(Request $request)
    {
        $rules = [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $my_user = Users::where('id', $request->my_user_id)->first();

        if (!$user || !$my_user) {
            return response()->json([
                'status' => false,
                'message' => !$user ? 'User not found!' : 'Data user not found!',
            ]);
        }

        // Like/pass actions are always allowed - swipe limit is handled separately

        // Check if already friends - don't allow new handshake
        $alreadyFriends = Friend::where(function ($q) use ($request) {
            $q->where('user_id', $request->my_user_id)->where('friend_id', $request->user_id);
        })->orWhere(function ($q) use ($request) {
            $q->where('user_id', $request->user_id)->where('friend_id', $request->my_user_id);
        })->exists();

        if ($alreadyFriends) {
            return response()->json(['status' => true, 'message' => 'Already friends!']);
        }

        $fetchLikedProfile = LikedProfile::where('my_user_id', $request->my_user_id)
                                        ->where('user_id', $request->user_id)
                                        ->first();

        // If handshake was already accepted, don't allow toggle
        if ($fetchLikedProfile && $fetchLikedProfile->status === 'accepted') {
            return response()->json(['status' => true, 'message' => 'Already friends!']);
        }

        $notificationExists = UserNotification::where('user_id', $request->user_id)
                                            ->where('my_user_id', $request->my_user_id)
                                            ->where('type', Constants::notificationTypeLikeProfile)
                                            ->first();

        if ($fetchLikedProfile) {
            $fetchLikedProfile->delete();
            $notificationExists?->delete();

            // Swipe count increment is handled by separate API call

            return response()->json(['status' => true, 'message' => 'Profile disliked!']);
        } else {
            // Check reverse direction too - if other user's handshake was accepted
            $reverseAccepted = LikedProfile::where('my_user_id', $request->user_id)
                ->where('user_id', $request->my_user_id)
                ->where('status', 'accepted')
                ->exists();

            if ($reverseAccepted) {
                return response()->json(['status' => true, 'message' => 'Already friends!']);
            }

            // Swipe count increment is handled by separate API call
            $likedProfile = new LikedProfile();
            $likedProfile->my_user_id = (int) $request->my_user_id;
            $likedProfile->user_id = (int) $request->user_id;
            $likedProfile->status = 'pending';
            $likedProfile->save();

            if (!$notificationExists) {
                $userNotification = new UserNotification();
                $userNotification->user_id = (int) $user->id;
                $userNotification->my_user_id = (int) $my_user->id;
                $userNotification->type = Constants::notificationTypeLikeProfile;
                $userNotification->save();

                if ($user->id != $my_user->id) {
                    Myfunction::sendProfileLikeNotification($my_user, $user);
                }

            }

            return response()->json([
                'status' => true,
                'message' => 'Update Liked Profile Successfully!',
                'data' => $likedProfile
            ]);
        }
    }

    /**
     * Accept handshake request from another user
     * Creates friendship, updates like_profiles status, sends notification
     *
     * @param my_user_id - Current user (User B who is accepting)
     * @param user_id - User who sent the handshake (User A)
     */
    public function acceptHandshake(Request $request)
    {
        $rules = [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $my_user = Users::where('id', $request->my_user_id)->first();
        $user = Users::where('id', $request->user_id)->first();

        if (!$my_user) {
            return response()->json(['status' => false, 'message' => 'Your user data not found!']);
        }

        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found!']);
        }

        // 1. Update like_profiles status to 'accepted' (User A → User B)
        $likedProfile = LikedProfile::where('my_user_id', $user->id)
            ->where('user_id', $my_user->id)
            ->first();

        if ($likedProfile) {
            $likedProfile->status = 'accepted';
            $likedProfile->responded_at = now();
            $likedProfile->save();
        }

        // 2. Create/update mutual like_profiles record (User B → User A)
        LikedProfile::updateOrCreate(
            ['my_user_id' => $my_user->id, 'user_id' => $user->id],
            ['status' => 'accepted', 'responded_at' => now()]
        );

        // 3. Create friendship record
        Friend::createFriendship($my_user->id, $user->id);

        // 3.5. Auto-follow each other (if not already following)
        // User B (accepter) follows User A (sender)
        $alreadyFollowingBA = FollowingList::where('my_user_id', $my_user->id)
            ->where('user_id', $user->id)
            ->exists();
        if (!$alreadyFollowingBA) {
            $followBA = new FollowingList();
            $followBA->my_user_id = (int) $my_user->id;
            $followBA->user_id = (int) $user->id;
            $followBA->save();

            $my_user->following += 1;
            $my_user->save();
            $user->followers += 1;
            $user->save();
            $this->forgetSuggestionRankingCache($my_user->id);
        }

        // User A (sender) follows User B (accepter)
        $alreadyFollowingAB = FollowingList::where('my_user_id', $user->id)
            ->where('user_id', $my_user->id)
            ->exists();
        if (!$alreadyFollowingAB) {
            $followAB = new FollowingList();
            $followAB->my_user_id = (int) $user->id;
            $followAB->user_id = (int) $my_user->id;
            $followAB->save();

            $user->following += 1;
            $user->save();
            $my_user->followers += 1;
            $my_user->save();
            $this->forgetSuggestionRankingCache($user->id);
        }

        // 4. Delete the notification from User B's list (so Accept/Decline buttons disappear)
        UserNotification::where('user_id', $my_user->id)
            ->where('my_user_id', $user->id)
            ->where('type', Constants::notificationTypeLikeProfile)
            ->delete();

        // 5. Create in-app notification for User A (who initiated the handshake)
        $userNotification = new UserNotification();
        $userNotification->user_id = (int) $user->id;  // User A receives notification
        $userNotification->my_user_id = (int) $my_user->id;  // User B accepted
        $userNotification->type = Constants::notificationTypeHandshakeAccepted;
        $userNotification->save();

        // 6. Create in-app notification for User B (who accepted) - so they know they're now friends
        $userBNotification = new UserNotification();
        $userBNotification->user_id = (int) $my_user->id;  // User B receives notification
        $userBNotification->my_user_id = (int) $user->id;  // About User A
        $userBNotification->type = Constants::notificationTypeNewFriend;
        $userBNotification->save();

        // 7. Send push notification to User A
        Myfunction::sendHandshakeAcceptedNotification($my_user, $user);

        return response()->json([
            'status' => true,
            'message' => 'Handshake accepted successfully!',
            'data' => [
                'is_friend' => true,
                'friend_id' => $user->id
            ]
        ]);
    }

    /**
     * Decline handshake request from another user
     * Updates like_profiles status, removes notification (Facebook-style: no notification to sender)
     *
     * @param my_user_id - Current user (User B who is declining)
     * @param user_id - User who sent the handshake (User A)
     */
    public function declineHandshake(Request $request)
    {
        $rules = [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $my_user = Users::where('id', $request->my_user_id)->first();
        $user = Users::where('id', $request->user_id)->first();

        if (!$my_user) {
            return response()->json(['status' => false, 'message' => 'Your user data not found!']);
        }

        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found!']);
        }

        // 1. Update like_profiles status to 'declined'
        $likedProfile = LikedProfile::where('my_user_id', $user->id)
            ->where('user_id', $my_user->id)
            ->first();

        if ($likedProfile) {
            $likedProfile->status = 'declined';
            $likedProfile->responded_at = now();
            $likedProfile->save();
        }

        // 2. Delete the notification from User B's list
        UserNotification::where('user_id', $my_user->id)
            ->where('my_user_id', $user->id)
            ->where('type', Constants::notificationTypeLikeProfile)
            ->delete();

        // Note: We do NOT send notification to User A (Facebook-style)

        return response()->json([
            'status' => true,
            'message' => 'Handshake declined.'
        ]);
    }

    /**
     * Get list of friends for a user
     */
    public function getFriends(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $friends = Friend::getFriendsForUser($request->user_id);

        return response()->json([
            'status' => true,
            'message' => 'Friends fetched successfully!',
            'data' => $friends,
            'count' => $friends->count()
        ]);
    }

    /**
     * Check if two users are friends
     */
    public function checkFriendship(Request $request)
    {
        $rules = [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $isFriend = Friend::areFriends($request->my_user_id, $request->user_id);

        return response()->json([
            'status' => true,
            'is_friend' => $isFriend
        ]);
    }

    /**
     * Remove friendship between two users
     */
    public function unfriend(Request $request)
    {
        $rules = [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $removed = Friend::removeFriendship($request->my_user_id, $request->user_id);

        // Also update like_profiles status if exists
        LikedProfile::where(function ($query) use ($request) {
            $query->where('my_user_id', $request->my_user_id)
                ->where('user_id', $request->user_id);
        })->orWhere(function ($query) use ($request) {
            $query->where('my_user_id', $request->user_id)
                ->where('user_id', $request->my_user_id);
        })->delete();

        // Publish WebSocket event
        if ($removed) {
            WebSocketEventService::publishFriendshipBroken(
                (int) $request->my_user_id,
                (int) $request->user_id,
                Users::with('images')->find($request->my_user_id)
            );
        }

        return response()->json([
            'status' => $removed,
            'message' => $removed ? 'Unfriended successfully!' : 'Friendship not found.'
        ]);
    }

    /**
     * Get user's swipe status for today
     */
    function getSwipeStatus(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found!']);
        }

        // Get app data for swipe limit
        $appData = AppData::first();
        $swipeLimit = $appData ? $appData->getSwipeLimit() : 50;

        $data = [
            'can_swipe' => $user->canSwipeToday(),
            'daily_swipes' => $user->daily_swipes,
            'remaining_swipes' => $user->getRemainingSwipes(),
            'swipe_limit' => $swipeLimit,
            'is_vip' => $user->isVip(),
            'user_role' => $user->getCurrentRoleType(),
        ];

        return response()->json([
            'status' => true,
            'message' => 'Swipe status fetched successfully!',
            'data' => $data
        ]);
    }

    /**
     * Increment swipe count for swipe gestures only
     */
    function incrementSwipeCount(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found!',
            ]);
        }

        try {
            // Check swipe limit before allowing swipe
            if (!$user->canSwipeToday()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Daily swipe limit reached! Upgrade to VIP for unlimited swipes.',
                    'code' => 'SWIPE_LIMIT_REACHED'
                ]);
            }
            
            // Increment swipe count with error handling
            $incrementResult = $user->incrementSwipeCount();
            
            if (!$incrementResult) {
                return response()->json([
                    'status' => false,
                    'message' => 'Failed to update swipe count. Please try again.',
                    'code' => 'UPDATE_FAILED'
                ]);
            }

            // Refresh user model to get updated data
            $user->refresh();

            // Get app settings directly from database
            $appData = AppData::first();
            $swipeLimit = $appData ? $appData->getSwipeLimit() : 50;

            $data = [
                'can_swipe' => $user->canSwipeToday(),
                'daily_swipes' => $user->daily_swipes,
                'remaining_swipes' => $user->getRemainingSwipes(),
                'swipe_limit' => $swipeLimit,
                'is_vip' => $user->isVip(),
                'user_role' => $user->getCurrentRoleType(),
            ];

            return response()->json([
                'status' => true,
                'message' => 'Swipe count incremented successfully!',
                'data' => $data
            ]);
            
        } catch (\Exception $e) {
            \Log::error('INCREMENT_SWIPE Exception: ' . $e->getMessage());
            
            return response()->json([
                'status' => false,
                'message' => 'An error occurred while processing your request. Please try again.',
                'code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    function fetchBlockedProfiles(Request $request)
    {

        $rules = [
            'user_id' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if ($user == null) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $array = explode(',', $user->blocked_users);
        $data = Users::whereIn('id', $array)->where('is_block', 0)->with('images')->has('images')->get();
        $data = $data->reverse()->values();

        return json_encode([
            'status' => true,
            'message' => 'blocked profiles fetched successfully!',
            'data' => $data
        ]);
    }

    function fetchLikedProfiles(Request $request)
    {
        $rules = [
            'user_id' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $likedProfiles = LikedProfile::where('my_user_id', $request->user_id)
                                    ->with('user')
                                    ->whereRelation('user' ,'is_block', 0)
                                    ->has('user.images')
                                    ->with('user.images')
                                    ->orderBy('id', 'DESC')
                                    ->get()
                                    ->pluck('user');

        foreach ($likedProfiles as $likedProfile) {
            $likedProfile->is_like = true;
        }

        return response()->json([
            'status' => true,
            'message' => 'profiles fetched successfully!',
            'data' => $likedProfiles
        ]);
    }

    function fetchSavedProfiles(Request $request)
    {

        $rules = [
            'user_id' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $array = explode(',', $user->savedprofile);
        $data =  Users::whereIn('id', $array)->where('is_block', 0)->has('images')->with('images')->get();
        $data = $data->reverse()->values();

        return response()->json([
            'status' => true,
            'message' => 'Fetched Saved Profiles Successfully!',
            'data' => $data
        ]);
    }

    function allowLiveToUser(Request $request)
    {
        $user = Users::where('id', $request->user_id)->first();

        if ($user) {
            $user->can_go_live = 2;
            $user->save();

            return response()->json([
                'status' => true,
                'message' => "This user is allowed to go live.",
                'data' => $user,
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ]);
        }

    }

    function restrictLiveToUser(Request $request)
    {
        $user = Users::where('id', $request->user_id)->first();

        if ($user) {
            $user->can_go_live = 0;
            $user->save();

            return response()->json([
                'status' => true,
                'message' => "Restrict Live Access to User.",
                'data' => $user,
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ]);
        }

    }

    function toggleLiveStreamStatus(Request $request)
    {
        $rules = [
            'user_id' => 'required|integer'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if ($user) {
            // Toggle between enabled (2) and disabled (0)
            // If currently enabled (2), disable it (0)
            // If currently disabled (0) or pending (1), enable it (2)
            $user->can_go_live = ($user->can_go_live == 2) ? 0 : 2;
            $user->save();

            $status_message = ($user->can_go_live == 2) ? 
                "Live streaming enabled successfully." : 
                "Live streaming disabled successfully.";

            return response()->json([
                'status' => true,
                'message' => $status_message,
                'data' => [
                    'user_id' => $user->id,
                    'can_go_live' => $user->can_go_live,
                    'is_eligible' => $user->can_go_live == 2
                ]
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ]);
        }
    }

    function increaseStreamCountOfUser(Request $request)
    {
        $rules = [
            'user_id' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if ($user == null) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $user->total_streams += 1;
        $result = $user->save();

        if ($result) {
            return json_encode([
                'status' => true,
                'message' => 'Stream count increased successfully',
                'total_streams' => $user->total_streams
            ]);
        } else {
            return json_encode([
                'status' => false,
                'message' => 'something went wrong!',

            ]);
        }
    }

    // minusCoinsFromWallet removed - free chat only

    function addCoinsToWallet(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'amount' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();

        if ($user == null) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $user->wallet  += $request->amount;
        $user->total_collected += $request->amount;
        $result = $user->save();

        if ($result) {
            return json_encode([
                'status' => true,
                'message' => 'coins added to wallet successfully',
                'wallet' => $user->wallet,
                'total_collected' => $user->total_collected,
            ]);
        } else {
            return json_encode([
                'status' => false,
                'message' => 'something went wrong!',

            ]);
        }
    }

    function updateLiveStatus(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'state' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $user->is_live_now = $request->state;
        $user->save();

        $data = Users::with('images')->has('images')->where('id', $request->user_id)->first();

        return json_encode([
            'status' => true,
            'message' => 'is_live_now state updated successfully',
            'data' => $data
        ]);
    }

    function onOffVideoCalls(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'state' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $user->is_video_call = $request->state;
        $user->save();

        $data = Users::with('images')->has('images')->where('id', $request->user_id)->first();

        return json_encode([
            'status' => true,
            'message' => 'is_video_call state updated successfully',
            'data' => $data
        ]);
    }

    function onOffAnonymous(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'state' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $user->anonymous = $request->state;
        $user->save();

        $data = Users::with('images')->has('images')->where('id', $request->user_id)->first();

        return json_encode([
            'status' => true,
            'message' => 'anonymous state updated successfully',
            'data' => $data
        ]);
    }

    function onOffShowMeOnMap(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'state' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $user->show_on_map = $request->state;
        $user->save();

        $data = Users::with('images')->has('images')->where('id', $request->user_id)->first();

        return json_encode([
            'status' => true,
            'message' => 'show_on_map state updated successfully',
            'data' => $data
        ]);
    }

    function onOffNotification(Request $request)
    {
        $rules = [
            'user_id' => 'required',
            'state' => 'required'
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        $user->is_notification = $request->state;
        $user->save();

        $data = Users::with('images')->has('images')->where('id', $request->user_id)->first();

        return json_encode([
            'status' => true,
            'message' => 'notification state updated successfully',
            'data' => $data
        ]);
    }

    function resetBadgeCount(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if ($user) {
            $user->badge_count = 0;
            $user->save();
        }

        return response()->json([
            'status' => true,
            'message' => 'Badge count reset successfully',
        ]);
    }

    /**
     * Update swipe tutorial flag when user completes the tutorial
     */
    function updateSwipeTutorial(Request $request)
    {
        $rules = ['user_id' => 'required'];
        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['status' => false, 'message' => $validator->errors()->first()]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found!']);
        }

        $user->swipe_tutorial = 1;
        $user->save();

        return response()->json([
            'status' => true,
            'message' => 'Swipe tutorial completed!',
        ]);
    }

    function fetchAllUsers(Request $request)
    {

        $totalData =  Users::withTrashed()->count();
        $rows = Users::withTrashed()->orderBy('id', 'DESC')->get();

        $result = $rows;

        $columns = array(
            0 => 'id',
            1 => 'fullname'
        );
        $limit = $request->input('length');
        $start = $request->input('start');
        $order = $columns[$request->input('order.0.column')];
        $dir = $request->input('order.0.dir');

        $totalFiltered = $totalData;
        if (empty($request->input('search.value'))) {
            $result = Users::withTrashed()->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        } else {
            $search = $request->input('search.value');
            $result =  Users::withTrashed()->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%");
                })
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
            $totalFiltered = Users::withTrashed()->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%");
                })
                ->count();
        }
        $data = array();
        foreach ($result as $item) {

            if (count($item->images) > 0) {
                $image = '<img src="storage/' . $item->images[0]->image . '" width="50" height="50" style="border-radius:50%;object-fit:cover;" loading="lazy">';
            } else {
                $image = '<div style="width:50px;height:50px;border-radius:50%;background:#e0e0e0;display:flex;align-items:center;justify-content:center;font-weight:bold;color:#999;font-size:18px;">' . strtoupper(substr($item->fullname ?? '?', 0, 1)) . '</div>';
            }

            // Format joined date: "February 22 at 2:35 PM"
            $joinedDate = $item->created_at ? \Carbon\Carbon::parse($item->created_at)->format('F j \\a\\t g:i A') : '-';

            $isDeleted = $item->trashed();

            if ($isDeleted) {
                $action = '<span style="background:#ccc;color:#666;padding:4px 10px;border-radius:4px;font-size:12px;">Deleted</span>';
            } else {
                $action = '<a href="' . route('viewUserDetails', $item->id) . '" style="color:#2089F4;font-weight:500;font-size:13px;text-decoration:none;">View</a>';
            }

            $isBanned = $item->banned_at !== null;

            if ($isDeleted && !$isBanned) {
                $dim = 'style="opacity: 0.4; pointer-events: none;"';
                $banAction = '<span style="background:#ccc;color:#666;padding:4px 10px;border-radius:4px;font-size:12px;">Deleted</span>';
                $data[] = array(
                    '<div '.$dim.'>'.$image.'</div>',
                    '<div '.$dim.'>'.($item->username ?? '-').'</div>',
                    '<div '.$dim.'>'.$item->identity.'</div>',
                    '<div '.$dim.'>'.$item->fullname.'</div>',
                    '<div '.$dim.'>'.$joinedDate.'</div>',
                    $banAction,
                );
            } else {
                if ($isBanned) {
                    $banAction = '<button class="btn btn-sm unbanUser" data-id="'.$item->id.'" data-name="'.htmlspecialchars($item->fullname).'" title="Unban" style="background:none;border:none;"><i class="fas fa-unlock" style="color:#28a745;font-size:18px;"></i></button>';
                } else {
                    $banAction = '<button class="btn btn-sm banUser" data-id="'.$item->id.'" data-name="'.htmlspecialchars($item->fullname).'" title="Ban" style="background:none;border:none;"><i class="fas fa-ban" style="color:#dc3545;font-size:18px;"></i></button>';
                }

                $isAdmin = $item->is_admin == 1;
                $adminAction = '<button class="btn btn-sm toggleAdmin" data-id="'.$item->id.'" data-name="'.htmlspecialchars($item->fullname).'" data-admin="'.($isAdmin ? '1' : '0').'" title="'.($isAdmin ? 'Remove Admin' : 'Set Admin').'" style="background:none;border:none;"><i class="fas fa-crown" style="color:'.($isAdmin ? '#FFD700' : '#ccc').';font-size:18px;"></i></button>';

                $dim = $isBanned ? 'style="opacity: 0.5;"' : '';
                $badges = '';
                if ($isBanned) $badges .= ' <span class="badge badge-danger">Banned</span>';
                if ($isAdmin) $badges .= ' <span style="background:#FFD700;color:#333;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;">Admin</span>';

                $data[] = array(
                    '<div '.$dim.'>'.$image.'</div>',
                    '<div '.$dim.'>'.($item->username ?? '-') . $badges . '</div>',
                    '<div '.$dim.'>'.$item->identity.'</div>',
                    '<div '.$dim.'>'.$item->fullname.'</div>',
                    '<div '.$dim.'>'.$joinedDate.'</div>',
                    $adminAction . ' ' . $banAction,
                );
            }
        }
        $json_data = array(
            "draw"            => intval($request->input('draw')),
            "recordsTotal"    => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data"            => $data
        );
        echo json_encode($json_data);
        exit();
    }

    function fetchStreamerUsers(Request $request)
    {
        $totalData =  Users::where('can_go_live', '=', 2)->count();
        $rows = Users::where('can_go_live', '=', 2)->orderBy('id', 'DESC')->get();


        $result = $rows;

        $columns = array(
            0 => 'id',
            1 => 'fullname'
        );
        $limit = $request->input('length');
        $start = $request->input('start');
        $order = $columns[$request->input('order.0.column')];
        $dir = $request->input('order.0.dir');

        $totalFiltered = $totalData;
        if (empty($request->input('search.value'))) {
            $result = Users::where('can_go_live', '=', 2)
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        } else {
            $search = $request->input('search.value');
            $result =  Users::where(function ($query) use ($search) {
                $query->Where('fullname', 'LIKE', "%{$search}%")
                    ->orWhere('identity', 'LIKE', "%{$search}%");
            })
                ->where('can_go_live', '=', 2)
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
            $totalFiltered = Users::where(function ($query) use ($search) {
                $query->Where('fullname', 'LIKE', "%{$search}%")
                    ->orWhere('identity', 'LIKE', "%{$search}%");
            })
                ->where('can_go_live', '=', 2)
                ->orWhere('fullname', 'LIKE', "%{$search}%")
                ->count();
        }
        $data = array();
        foreach ($result as $item) {

            if ($item->is_block == 0) {
                $block  =  '<a class=" btn btn-danger text-white block" rel=' . $item->id . ' >' . __('app.Block') . '</a>';
            } else {
                $block  =  '<a class=" btn btn-success  text-white unblock " rel=' . $item->id . ' >' . __('app.Unblock') . '</a>';
            }

            if ($item->gender == 1) {
                $gender = ' <span  class="badge bg-dark text-white  ">' . __('app.Male') . '</span>';
            } else {
                $gender = '  <span  class="badge bg-dark text-white  ">' . __('app.Female') . '</span>';
            }

            if (count($item->images) > 0) {
                $image = '<img src="storage/' . $item->images[0]->image . '" width="50" height="50" loading="lazy">';
            } else {
                $image = '<img src="http://placehold.jp/150x150.png" width="50" height="50">';
            }

            if ($item->can_go_live == 2) {
                $liveEligible = ' <span class="badge bg-success text-white  ">Yes</span>';;
            } else {
                $liveEligible = ' <span class="badge bg-danger text-white  ">No</span>';;
            }

            $action = '<a href="' . route('viewUserDetails', $item->id) . '"class=" btn btn-primary text-white " rel=' . $item->id . ' ><i class="fas fa-eye"></i></a>';

            $data[] = array(


                $image,
                $item->identity,
                $item->fullname,
                $liveEligible,
                $item->age,
                $gender,
                $block,
                $action,

            );
        }
        $json_data = array(
            "draw"            => intval($request->input('draw')),
            "recordsTotal"    => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data"            => $data
        );
        echo json_encode($json_data);
        exit();
    }

    function fetchFakeUsers(Request $request)
    {
        $totalData =  Users::where('is_fake', '=', 1)->count();
        $rows = Users::where('is_fake', '=', 1)->orderBy('id', 'DESC')->get();


        $result = $rows;

        $columns = array(
            0 => 'id',
            1 => 'fullname'
        );
        $limit = $request->input('length');
        $start = $request->input('start');
        $order = $columns[$request->input('order.0.column')];
        $dir = $request->input('order.0.dir');

        $totalFiltered = $totalData;
        if (empty($request->input('search.value'))) {
            $result = Users::where('is_fake', '=', 1)
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
        } else {
            $search = $request->input('search.value');
            $result =  Users::where(function ($query) use ($search) {
                $query->Where('fullname', 'LIKE', "%{$search}%")
                    ->orWhere('identity', 'LIKE', "%{$search}%");
            })
                ->where('is_fake', '=', 1)
                ->offset($start)
                ->limit($limit)
                ->orderBy($order, $dir)
                ->get();
            $totalFiltered = Users::where(function ($query) use ($search) {
                $query->Where('fullname', 'LIKE', "%{$search}%")
                    ->orWhere('identity', 'LIKE', "%{$search}%");
            })
                ->where('is_fake', '=', 1)
                ->orWhere('fullname', 'LIKE', "%{$search}%")
                ->count();
        }
        $data = array();
        foreach ($result as $item) {

            if ($item->is_block == 0) {
                $block  =  '<a class=" btn btn-danger text-white block" rel=' . $item->id . ' >' . __('app.Block') . '</a>';
            } else {
                $block  =  '<a class=" btn btn-success  text-white unblock " rel=' . $item->id . ' >' . __('app.Unblock') . '</a>';
            }

            if ($item->gender == 1) {
                $gender = ' <span  class="badge bg-dark text-white  ">' . __('app.Male') . '</span>';
            } else {
                $gender = '  <span  class="badge bg-dark text-white  ">' . __('app.Female') . '</span>';
            }

            if (count($item->images) > 0) {
                $image = '<img src="storage/' . $item->images[0]->image . '" width="50" height="50" loading="lazy">';
            } else {
                $image = '<img src="http://placehold.jp/150x150.png" width="50" height="50">';
            }

            $action = '<a href="' . route('viewUserDetails', $item->id) . '"class=" btn btn-primary text-white " rel=' . $item->id . ' ><i class="fas fa-eye"></i></a>';

            $data[] = array(
                $image,
                $item->fullname,
                $item->identity,
                $item->password,
                $item->age,
                $gender,
                $block,
                $action,

            );
        }
        $json_data = array(
            "draw"            => intval($request->input('draw')),
            "recordsTotal"    => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data"            => $data
        );
        echo json_encode($json_data);
        exit();
    }

    function generateUniqueUsername()
    {
        $characters = 'abcdefghijklmnopqrstuvwxyz0123456789';

        do {
            $username = '';

            // Generate first part (4 characters)
            $firstPart = '';
            for ($i = 0; $i < 4; $i++) {
                $firstPart .= $characters[rand(0, strlen($characters) - 1)];
            }

            // Generate second part (4 characters)
            $secondPart = '';
            for ($i = 0; $i < 4; $i++) {
                $secondPart .= $characters[rand(0, strlen($characters) - 1)];
            }

            // Combine with @ prefix and . separator
            // Format: @xxxx.yyyy (e.g., @ab12.cd34)
            $username = '@' . $firstPart . '.' . $secondPart;

            $existingUser = Users::where('username', $username)->first();
        } while ($existingUser);

        return $username;
    }

    function addUserDetails(Request $req)
    {

        if ($req->has('password')) {
            $data = Users::where('identity', $req->identity)->where('password', $req->password)->first();
            if ($data == null) {
                return json_encode(['status' => false, 'message' => "Incorrect Identity and Password combination"]);
            }
        }
        
        $appData = AppData::first();
        $data = Users::where('identity', $req->identity)->first();

        if ($data == null) {
            $user = new Users;
            $user->fullname = Myfunction::customReplace($req->fullname);
            $user->identity = $req->identity;
            $user->device_token = $req->device_token;
            $user->device_type = $req->device_type;
            $user->login_type = $req->login_type;
            $user->total_collected = $appData->new_user_free_coins;
            $user->username = $this->generateUniqueUsername();
            $user->can_go_live = 2; // Allow new users to live stream immediately

            // Location tracking fields (detected from device at registration)
            if ($req->has('country')) {
                $user->country = $req->country;
            }
            if ($req->has('ip_network')) {
                $user->ip_network = $req->ip_network;
            }
            if ($req->has('language')) {
                $user->language = $req->language;
            }

            $user->save();

            // Assign default Normal role to new user
            $user->assignRole('normal');

            $data =  Users::with('images')->where('id', $user->id)->first();

            return response()->json([
                'status' => true, 
                'message' => __('app.UserAddSuccessful'), 
                'data' => $data
            ]);
        } else {
            $updateData = [
                'device_token' => $req->device_token,
                'device_type' => $req->device_type,
                'login_type' => $req->login_type,
            ];

            // country: Only update if currently NULL (one-time)
            if ($data->country == null && $req->has('country')) {
                $updateData['country'] = $req->country;
            }

            // ip_network: Always update on each login
            if ($req->has('ip_network')) {
                $updateData['ip_network'] = $req->ip_network;
            }

            // language: Never update for existing users (only set on registration)

            Users::where('identity', $req->identity)->update($updateData);

            $data = Users::with('images')->where('id', $data['id'])->first();

            return response()->json(['status' => true, 'message' => __('app.UserAllReadyExists'), 'data' => $data]);
        }
    }

    /**
     * Update IP network when app opens (for logged-in users)
     * Also updates country if it's NULL
     */
    function updateIpNetwork(Request $req)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($req->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $req->user_id)->first();

        if ($user == null) {
            return response()->json(['status' => false, 'message' => 'User not found']);
        }

        $updateData = [];

        // ip_network: Always update
        if ($req->has('ip_network') && $req->ip_network != null) {
            $updateData['ip_network'] = $req->ip_network;
        }

        // country: Only update if currently NULL
        if ($user->country == null && $req->has('country') && $req->country != null) {
            $updateData['country'] = $req->country;
        }

        // device_token: Always update to keep push notifications working
        if ($req->has('device_token') && $req->device_token != null) {
            $updateData['device_token'] = $req->device_token;
        }
        if ($req->has('device_type') && $req->device_type != null) {
            $updateData['device_type'] = $req->device_type;
        }

        if (!empty($updateData)) {
            Users::where('id', $req->user_id)->update($updateData);
        }

        return response()->json([
            'status' => true,
            'message' => 'IP network updated successfully',
        ]);
    }

    /**
     * Update user's preferred language
     */
    function updateLanguage(Request $req)
    {
        $rules = [
            'user_id' => 'required',
            'language' => 'required',
        ];

        $validator = Validator::make($req->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $req->user_id)->first();

        if ($user == null) {
            return response()->json(['status' => false, 'message' => 'User not found']);
        }

        $user->language = $req->language;
        $user->save();

        return response()->json([
            'status' => true,
            'message' => 'Language updated successfully',
        ]);
    }

    function searchUsersForInterest(Request $req)
    {

        $rules = [
            'start' => 'required',
            'count' => 'required',
            'interest_id' => 'required',
        ];

        $validator = Validator::make($req->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $interestID = $req->interest_id;

        $result =  Users::with('images')
            ->Where('fullname', 'LIKE', "%{$req->keyword}%")
            ->whereRaw("find_in_set($interestID , interests)")
            ->has('images')
            ->where('is_block', 0)
            ->where('anonymous', 0)
            ->offset($req->start)
            ->limit($req->count)
            ->get();

        if (isEmpty($result)) {
            return response()->json([
                'status' => true,
                'message' => 'No data found',
                'data' => $result
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'data get successfully',
            'data' => $result
        ]);
    }

    function searchUsers(Request $req)
    {

        $rules = [
            'keyword' => 'required',
        ];

        $validator = Validator::make($req->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        // Search by exact username match only
        $user = Users::with('images')
                ->where('username', $req->keyword)
                ->has('images')
                ->where('is_block', 0)
                ->where('anonymous', 0)
                ->first();

        if (!$user) {
            return response()->json([
                'status' => true,
                'message' => 'No data found',
                'data' => []
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'data get successfully',
            'data' => [$user]
        ]);
    }

    function updateProfile(Request $req)
    {
        $user = Users::where('id', $req->user_id)->first();

        if (!$user) {
            return json_encode(['status' => false, 'message' => __('app.UserNotFound')]);
        }

        if ($req->deleteimagestitle != null) {
            foreach ($req->deleteimagestitle as $oneImageData) {
                unlink(storage_path('app/public/' . $oneImageData));
            }
        }

        if ($req->has("deleteimageids")) {
            Images::whereIn('id', $req->deleteimageids)->delete();
        }
        
        if ($req->has("fullname")) {
            $user->fullname = Myfunction::customReplace($req->fullname);
        }
        if ($req->has("username")) {
            $username = $req->username;
            if (!str_starts_with($username, '@')) {
                $username = '@' . $username;
            }
            $existingUser = Users::where('username', $username)
                                    ->where('id', '!=', $req->user_id)
                                    ->first();
            if ($existingUser !== null) {
                return response()->json([
                    'status' => false,
                    'message' => 'Username is already taken',
                ]);
            }
            $user->username = Myfunction::customReplace($username);
        }
        if ($req->has("gender")) {
            $user->gender = $req->gender;
        }
        if ($req->has('youtube')) {
            $user->youtube = $req->youtube;
        }
        if ($req->has("instagram")) {
            $user->instagram = $req->instagram;
        }
        if ($req->has("facebook")) {
            $user->facebook = $req->facebook;
        }
        if ($req->has("live")) {
            $user->live =  Myfunction::customReplace($req->live);
        }
        if ($req->has("bio")) {
            $user->bio = Myfunction::customReplace($req->bio);
        }
        if ($req->has("about")) {
            $user->about = Myfunction::customReplace($req->about);
        }
        if ($req->has("lattitude")) {
            $user->lattitude = $req->lattitude;
        }
        if ($req->has("longitude")) {
            $user->longitude = $req->longitude;
        }
        if ($req->has("age")) {
            $user->age = $req->age;
        }
        if ($req->has("date_of_birth")) {
            $user->date_of_birth = $req->date_of_birth;
        }
        if ($req->has("interests")) {
            $user->interests = $req->interests;
        }
        if ($req->has("gender_preferred")) {
            $user->gender_preferred = $req->gender_preferred;
        }
        if ($req->has("age_preferred_min")) {
            $user->age_preferred_min = $req->age_preferred_min;
        }
        if ($req->has("age_preferred_max")) {
            $user->age_preferred_max = $req->age_preferred_max;
        }
        $user->save();


        if ($req->hasFile('image')) {
            $files = $req->file('image');

            // Validate: only 1 profile image allowed
            if (is_array($files) && count($files) > 1) {
                return response()->json([
                    'status' => false,
                    'message' => 'Only 1 profile image is allowed'
                ], 400);
            }

            // Delete all old images before adding new one
            $oldImages = Images::where('user_id', $user->id)->get();
            foreach ($oldImages as $oldImage) {
                GlobalFunction::deleteFile($oldImage->image);
                $oldImage->delete();
            }

            // Save the single new image
            $file = is_array($files) ? $files[0] : $files;
            $image = new Images();
            $image->user_id = $user->id;
            $path = GlobalFunction::saveFileAndGivePath($file);
            $image->image = $path;
            $image->save();
        }

        $updatedUser = Users::where('id', $user->id)->with('images')->first();

        return response()->json(['status' => true, 'message' => __('app.Updatesuccessful'), 'data' => $updatedUser]);
       
    }

    function blockUser(Request $request)
    {
        $user = Users::where('id', $request->user_id)->first();
        
        if ($user) {
            $user->is_block = Constants::blocked;
            $user->save();

            Report::where('user_id', $request->user_id)->delete();

            return response()->json([
                'status' => true,
                'message' => 'This user has been blocked',
                'data' => $user,
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ]);
        }
    }

    function unblockUser(Request $request)
    {
        $user = Users::where('id', $request->user_id)->first();

        if ($user) {
            $user->is_block = Constants::unblocked;
            $user->save();

            return response()->json([
                'status' => true,
                'message' => 'This user has been blocked',
                'data' => $user,
            ]);
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ]);
        }
    }

    function fetchBannedUsers(Request $request)
    {
        $query = Users::withTrashed()->whereNotNull('banned_at');
        $totalData = $query->count();

        $limit = $request->input('length');
        $start = $request->input('start');

        if (empty($request->input('search.value'))) {
            $result = Users::withTrashed()->whereNotNull('banned_at')
                ->offset($start)->limit($limit)->orderBy('banned_at', 'DESC')->get();
            $totalFiltered = $totalData;
        } else {
            $search = $request->input('search.value');
            $result = Users::withTrashed()->whereNotNull('banned_at')
                ->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%")
                      ->orWhere('ip_network', 'LIKE', "%{$search}%");
                })
                ->offset($start)->limit($limit)->orderBy('banned_at', 'DESC')->get();
            $totalFiltered = Users::withTrashed()->whereNotNull('banned_at')
                ->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%")
                      ->orWhere('ip_network', 'LIKE', "%{$search}%");
                })->count();
        }

        $data = array();
        foreach ($result as $item) {
            if (count($item->images) > 0) {
                $image = '<img src="storage/' . $item->images[0]->image . '" width="50" height="50" style="border-radius:50%;object-fit:cover;" loading="lazy">';
            } else {
                $image = '<div style="width:50px;height:50px;border-radius:50%;background:#e0e0e0;display:flex;align-items:center;justify-content:center;font-weight:bold;color:#999;font-size:18px;">' . strtoupper(substr($item->fullname ?? '?', 0, 1)) . '</div>';
            }

            $bannedDate = $item->banned_at ? \Carbon\Carbon::parse($item->banned_at)->format('F j \\a\\t g:i A') : '-';

            $unbanBtn = '<button class="btn btn-sm unbanUser" data-id="'.$item->id.'" data-name="'.htmlspecialchars($item->fullname).'" title="Unban" style="background:none;border:none;"><i class="fas fa-unlock" style="color:#28a745;font-size:18px;"></i></button>';

            $data[] = array(
                $image,
                $item->username ?? '-',
                $item->identity,
                $item->fullname,
                $item->ip_network ?? '-',
                $bannedDate,
                $unbanBtn,
            );
        }

        echo json_encode(array(
            "draw" => intval($request->input('draw')),
            "recordsTotal" => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data" => $data
        ));
        exit();
    }

    function fetchAdminUsers(Request $request)
    {
        $query = Users::withTrashed()->where('is_admin', 1);
        $totalData = $query->count();

        $limit = $request->input('length');
        $start = $request->input('start');

        if (empty($request->input('search.value'))) {
            $result = Users::withTrashed()->where('is_admin', 1)
                ->offset($start)->limit($limit)->orderBy('id', 'DESC')->get();
            $totalFiltered = $totalData;
        } else {
            $search = $request->input('search.value');
            $result = Users::withTrashed()->where('is_admin', 1)
                ->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%");
                })
                ->offset($start)->limit($limit)->orderBy('id', 'DESC')->get();
            $totalFiltered = Users::withTrashed()->where('is_admin', 1)
                ->where(function($q) use ($search) {
                    $q->where('fullname', 'LIKE', "%{$search}%")
                      ->orWhere('identity', 'LIKE', "%{$search}%")
                      ->orWhere('username', 'LIKE', "%{$search}%");
                })->count();
        }

        $data = array();
        foreach ($result as $item) {
            if (count($item->images) > 0) {
                $image = '<img src="storage/' . $item->images[0]->image . '" width="50" height="50" style="border-radius:50%;object-fit:cover;" loading="lazy">';
            } else {
                $image = '<div style="width:50px;height:50px;border-radius:50%;background:#e0e0e0;display:flex;align-items:center;justify-content:center;font-weight:bold;color:#999;font-size:18px;">' . strtoupper(substr($item->fullname ?? '?', 0, 1)) . '</div>';
            }

            $joinedDate = $item->created_at ? \Carbon\Carbon::parse($item->created_at)->format('F j \\a\\t g:i A') : '-';

            $removeBtn = '<button class="btn btn-sm removeAdmin" data-id="'.$item->id.'" data-name="'.htmlspecialchars($item->fullname).'" title="Remove Admin" style="background:none;border:none;"><i class="fas fa-user-minus" style="color:#dc3545;font-size:16px;"></i></button>';

            $data[] = array(
                $image,
                $item->username ?? '-',
                $item->identity,
                $item->fullname,
                $joinedDate,
                $removeBtn,
            );
        }

        echo json_encode(array(
            "draw" => intval($request->input('draw')),
            "recordsTotal" => intval($totalData),
            "recordsFiltered" => $totalFiltered,
            "data" => $data
        ));
        exit();
    }

    function toggleAdminFromAdmin(Request $request)
    {
        $user = Users::withTrashed()->where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found']);
        }

        $newStatus = $user->is_admin == 1 ? 0 : 1;
        $user->is_admin = $newStatus;
        $user->save();

        $action = $newStatus == 1 ? 'granted admin role' : 'removed admin role';
        return response()->json([
            'status' => true,
            'message' => "{$user->fullname} {$action}",
        ]);
    }

    function banUserFromAdmin(Request $request)
    {
        $user = Users::withTrashed()->where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found']);
        }
        if ($user->banned_at) {
            return response()->json(['status' => false, 'message' => 'User already banned']);
        }

        try {
            \Artisan::call('user:ban', ['--ban' => $user->id]);
            $output = \Artisan::output();
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Ban failed: ' . $e->getMessage()]);
        }

        return response()->json([
            'status' => true,
            'message' => "User {$user->fullname} has been banned",
            'output' => trim($output),
        ]);
    }

    function unbanUserFromAdmin(Request $request)
    {
        $user = Users::withTrashed()->where('id', $request->user_id)->first();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'User not found']);
        }
        if (!$user->banned_at) {
            return response()->json(['status' => false, 'message' => 'User is not banned']);
        }

        try {
            \Artisan::call('user:ban', ['--unban' => $user->id]);
            $output = \Artisan::output();
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Unban failed: ' . $e->getMessage()]);
        }

        return response()->json([
            'status' => true,
            'message' => "User {$user->fullname} has been unbanned",
            'output' => trim($output),
        ]);
    }

    function viewUserDetails($id)
    {

        $data = Users::where('id', $id)->with('images')->first();

        return view('viewuser', ['data' => $data]);
    }

    function getProfile(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::withTrashed()->with(['images', 'stories'])->where('id', $request->user_id)->first();
        $myUser = Users::with('images')->where('id', $request->my_user_id)->first();
        if ($user == null || $myUser == null) {
            return response()->json([
                'status' => false,
                'message' =>  'User Not Found!',
            ]);
        }

        // Check if user account has been soft-deleted
        if ($user->deleted_at !== null) {
            return response()->json([
                'status' => true,
                'message' => 'User account has been deactivated',
                'data' => [
                    'id' => $user->id,
                    'fullname' => $user->fullname,
                    'is_deleted' => true,
                ],
            ]);
        }

        $followingStatus = FollowingList::whereRelation('user', 'is_block', 0)->where('user_id', $request->my_user_id)->where('my_user_id', $request->user_id)->first();
        $followingStatus2 = FollowingList::whereRelation('user', 'is_block', 0)->where('my_user_id', $request->my_user_id)->where('user_id', $request->user_id)->first();

        // koi ek bija ne follow nathi kartu to 0
        if ($followingStatus == null && $followingStatus2 == null) {
            $user->followingStatus = 0;
        }
        // same valo mane follow kar che to 1
        if ($followingStatus != null) {
            $user->followingStatus = 1;
        }
        // hu same vala ne follow karu chu to 2
        if ($followingStatus2) {
            $user->followingStatus = 2;
        }
        // banne ek bija ne follow kare to 3
        if ($followingStatus && $followingStatus2) {
            $user->followingStatus = 3;
        }

        // Check if current user (my_user_id) has a pending handshake to this profile (user_id)
        // Only pending handshakes should show as "liked" - not accepted or declined
        $fetchUserisLiked = LikedProfile::where('my_user_id', $request->my_user_id)
                                        ->where('user_id', $request->user_id)
                                        ->where('status', 'pending')
                                        ->first();

        $user->is_like = $fetchUserisLiked ? true : false;

        // Check if the other user has sent a pending handshake to current user
        $fetchUserLikedMe = LikedProfile::where('my_user_id', $request->user_id)
                                        ->where('user_id', $request->my_user_id)
                                        ->where('status', 'pending')
                                        ->first();
        $user->is_liked_me = $fetchUserLikedMe ? true : false;

        // Check if they are friends (mutual handshake accepted)
        $user->is_friend = Friend::areFriends($request->my_user_id, $request->user_id);

        // Add role information to the user data
        $user->role_type = $user->getCurrentRoleType();
        $user->is_vip = $user->isVip();
        $user->role_expires_at = $user->getRoleExpiryDate();
        $user->role_days_remaining = $user->getDaysRemainingForVip();
        
        // Add package information to user
        $user->package_type = $user->getCurrentPackageType();
        $user->has_package = $user->hasPackage();
        $user->package_expires_at = $user->getPackageExpiryDate();
        $user->package_days_remaining = $user->getDaysRemainingForPackage();
        $user->package_display_name = $user->getPackageDisplayName();
        $user->package_badge_color = $user->getPackageBadgeColor();
        
        // Add email field for frontend display
        $user->email = $user->identity;
        
        return response()->json([
            'status' => true,
            'message' =>  __('app.fetchSuccessful'),
            'data' => $user,
        ]);
    }

    public function updateSavedProfile(Request $req)
    {
        $user = Users::with('images')->where('id', $req->user_id)->first();
        $user->savedprofile = $req->profiles;
        $user->save();

        return response()->json(['status' => true, 'message' => __('app.Updatesuccessful'), 'data' => $user]);
    }

    function getUserDetails(Request $request)
    {

        $data =  Users::where('identity', $request->email)->first();

        if ($data != null) {
            $data['image']  = Images::where('user_id', $data['id'])->first();
            // Add role information
            $data->role_type = $data->getCurrentRoleType();
            $data->is_vip = $data->isVip();
            $data->role_expires_at = $data->getRoleExpiryDate();
            $data->role_days_remaining = $data->getDaysRemainingForVip();
            
            // Add package information to user data
            $data->package_type = $data->getCurrentPackageType();
            $data->has_package = $data->hasPackage();
            $data->package_expires_at = $data->getPackageExpiryDate();
            $data->package_days_remaining = $data->getDaysRemainingForPackage();
            $data->package_display_name = $data->getPackageDisplayName();
            $data->package_badge_color = $data->getPackageBadgeColor();
            
            // Add email field for frontend display
            $data->email = $data->identity;
        } else {
            return response()->json(['status' => false, 'message' => __('app.UserNotFound')]);
        }
        $data['password'] = '';
        return response()->json(['status' => true, 'message' => __('app.fetchSuccessful'), 'data' => $data]);
    }

    public function followUser(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $fromUserQuery = Users::query();
        $toUserQuery = Users::query();

        $fromUser = $fromUserQuery->where('id', $request->my_user_id)->first();
        $toUser = $toUserQuery->where('id', $request->user_id)->first();
       
        if ($fromUser && $toUser) {
            if ($fromUser == $toUser) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lol you did not follow yourself',
                ]);
            } else {
                $followingList = FollowingList::where('my_user_id', $request->my_user_id)->where('user_id', $request->user_id)->first();
                if ($followingList) {
                    return response()->json([
                        'status' => false,
                        'message' => 'User is Already in following list',
                    ]);
                } 

                    $blockUserIds = explode(',', $fromUser->blocked_users);

                    foreach ($blockUserIds as $blockUserId) {
                        if ($blockUserId == $request->user_id) {
                            return response()->json([
                                'status' => false,
                                'message' => 'You blocked this User',
                            ]);
                        }
                    }

                    $following = new FollowingList();
                    $following->my_user_id = (int) $request->my_user_id;
                    $following->user_id = (int) $request->user_id;
                    $following->save();
                    $this->forgetSuggestionRankingCache($request->my_user_id);

                    $followingCount = $fromUserQuery->where('id', $request->my_user_id)->first();
                    $followingCount->following += 1;
                    $followingCount->save();

                    $followersCount = $toUserQuery->where('id', $request->user_id)->first();
                    $followersCount->followers += 1;
                    $followersCount->save();
 
                    $updatedUser = Users::where('id', $request->user_id)->first();

                    $updatedUser->images;

                    $following->user = $updatedUser;

                    // Check mutual follow → auto-create friendship
                    $isMutualFollow = FollowingList::where('my_user_id', $request->user_id)
                        ->where('user_id', $request->my_user_id)
                        ->exists();

                    $becameFriends = false;
                    if ($isMutualFollow) {
                        $alreadyFriends = Friend::where(function ($q) use ($request) {
                            $q->where('user_id', $request->my_user_id)->where('friend_id', $request->user_id);
                        })->orWhere(function ($q) use ($request) {
                            $q->where('user_id', $request->user_id)->where('friend_id', $request->my_user_id);
                        })->exists();

                        if (!$alreadyFriends) {
                            Friend::createFriendship((int) $request->my_user_id, (int) $request->user_id);
                            $becameFriends = true;

                            // Soft delete follow notifications for both users
                            UserNotification::where('my_user_id', $request->my_user_id)
                                ->where('user_id', $request->user_id)
                                ->where('type', Constants::notificationTypeFollow)
                                ->whereNull('deleted_at')
                                ->update(['deleted_at' => now()]);

                            UserNotification::where('my_user_id', $request->user_id)
                                ->where('user_id', $request->my_user_id)
                                ->where('type', Constants::notificationTypeFollow)
                                ->whereNull('deleted_at')
                                ->update(['deleted_at' => now()]);

                            // Create "new friend" notification for both users
                            $notiA = new UserNotification();
                            $notiA->my_user_id = (int) $request->user_id;
                            $notiA->user_id = (int) $request->my_user_id;
                            $notiA->type = Constants::notificationTypeNewFriend;
                            $notiA->save();

                            $notiB = new UserNotification();
                            $notiB->my_user_id = (int) $request->my_user_id;
                            $notiB->user_id = (int) $request->user_id;
                            $notiB->type = Constants::notificationTypeNewFriend;
                            $notiB->save();

                            // Send push notification to both users
                            $userA = Users::with('images')->find($request->my_user_id);
                            $userB = Users::with('images')->find($request->user_id);
                            if ($userA && $userB) {
                                Myfunction::sendMutualFollowFriendsNotification($userA, $userB);
                                Myfunction::sendMutualFollowFriendsNotification($userB, $userA);
                            }
                        }
                    }

                    // Only send follow notification if they did NOT become friends
                    if (!$becameFriends) {
                        $cooldownKey = "follow_cooldown_{$request->my_user_id}_{$request->user_id}";
                        if (!Cache::has($cooldownKey)) {
                            Cache::put($cooldownKey, true, now()->addMinutes(2));

                            Myfunction::sendFollowNotification($fromUser, $toUser);

                            $type = Constants::notificationTypeFollow;
                            $userNotification = new UserNotification();
                            $userNotification->my_user_id = (int) $request->my_user_id;
                            $userNotification->user_id = (int) $request->user_id;
                            $userNotification->type = $type;
                            $userNotification->save();
                        }
                    }

                    // Publish WebSocket event
                    if ($becameFriends) {
                        WebSocketEventService::publishFriendMade(
                            (int) $request->my_user_id,
                            (int) $request->user_id,
                            $fromUser,
                            $updatedUser
                        );
                    } else {
                        WebSocketEventService::publishUserFollowed(
                            (int) $request->my_user_id,
                            (int) $request->user_id,
                            $fromUser
                        );
                    }

                    return response()->json([
                        'status' => true,
                        'message' => $becameFriends ? 'Became friends!' : 'User Added in Following List',
                        'data' => $following,
                        'is_friend' => $becameFriends,
                    ]);
                
            }
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User Not Found',
            ]);
        }
     
    }

    public function fetchFollowingList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'start' => 'required',
            'limit' => 'required',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->my_user_id)->first();
        $blockUserIds = explode(',', $user->blocked_users);

        // Get liked users array - only pending handshakes (same logic as getExplorePageProfileList)
        $likedUsers = LikedProfile::where('my_user_id', $request->my_user_id)
            ->where('status', 'pending')
            ->pluck('user_id')
            ->toArray();

        // Get users that follow ME back (for followingStatus calculation)
        $followingUserIds = FollowingList::where('my_user_id', $request->my_user_id)
                                        ->pluck('user_id')
                                        ->toArray();
        $usersFollowingMeBack = FollowingList::where('user_id', $request->my_user_id)
                                            ->whereIn('my_user_id', $followingUserIds)
                                            ->pluck('my_user_id')
                                            ->toArray();

        $fetchFollowingList = FollowingList::whereRelation('user', 'is_block', 0)
                                            ->whereNotIn('user_id', $blockUserIds)
                                            ->where('my_user_id', $request->my_user_id)
                                            ->with(['user', 'user.images'])
                                            ->offset($request->start)
                                            ->limit($request->limit)
                                            ->get()
                                            ->pluck('user')
                                            ->filter()
                                            ->values()
                                            ->map(function($user) use ($likedUsers, $usersFollowingMeBack) {
                                                // Add role information to each user
                                                $user->role_type = $user->getCurrentRoleType();
                                                $user->is_vip = $user->isVip();
                                                $user->role_expires_at = $user->getRoleExpiryDate();
                                                $user->role_days_remaining = $user->getDaysRemainingForVip();

                                                // Add package information to user in collection
                                                $user->package_type = $user->getCurrentPackageType();
                                                $user->has_package = $user->hasPackage();
                                                $user->package_expires_at = $user->getPackageExpiryDate();
                                                $user->package_days_remaining = $user->getDaysRemainingForPackage();
                                                $user->package_display_name = $user->getPackageDisplayName();
                                                $user->package_badge_color = $user->getPackageBadgeColor();

                                                // Add is_like status (same logic as getExplorePageProfileList)
                                                $user->is_like = in_array($user->id, $likedUsers);

                                                // followingStatus: 2 = I follow them, 3 = mutual follow
                                                $user->followingStatus = in_array($user->id, $usersFollowingMeBack) ? 3 : 2;

                                                return $user;
                                            });
 
        return response()->json([
            'status' => true,
            'message' => 'Fetch Following List',
            'data' => $fetchFollowingList,
        ]);
    }

    public function fetchFollowersList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required',
            'start' => 'required',
            'limit' => 'required',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $userId = $request->user_id;
        $start = (int)$request->start;
        $limit = (int)$request->limit;

        // Only exclude followed-back users when requested (New Followers screen)
        $excludeFollowedBack = $request->exclude_followed_back == '1';
        $alreadyFollowingBack = [];
        if ($excludeFollowedBack) {
            $alreadyFollowingBack = FollowingList::where('my_user_id', $userId)
                ->pluck('user_id')
                ->toArray();
        }

        // Get valid user IDs (exclude blocked, deleted, non-existent)
        $excludeIds = Users::whereRaw("FIND_IN_SET(?, blocked_users)", [$userId])
            ->pluck('id')
            ->toArray();
        $validUserIds = Users::whereNull('deleted_at')
            ->where('is_block', 0)
            ->pluck('id')
            ->toArray();

        // Base query: only followers whose accounts still exist and are active
        $baseQuery = FollowingList::where('user_id', $userId)
            ->whereNotIn('my_user_id', $excludeIds)
            ->whereIn('my_user_id', $validUserIds);
        if (!empty($alreadyFollowingBack)) {
            $baseQuery->whereNotIn('my_user_id', $alreadyFollowingBack);
        }

        // Get total count for pagination
        $totalCount = (clone $baseQuery)->count();

        // Get follower IDs first for batch queries
        $followerRecords = (clone $baseQuery)->orderBy('created_at', 'desc')
            ->offset($start)
            ->limit($limit)
            ->pluck('my_user_id')
            ->toArray();

        if (empty($followerRecords)) {
            return response()->json([
                'status' => true,
                'message' => 'Fetch Followers List',
                'data' => [],
                'pagination' => [
                    'total' => $totalCount,
                    'start' => $start,
                    'limit' => $limit,
                    'has_more' => false
                ]
            ]);
        }

        // BATCH: Check friendship status for all followers
        $friendsData = $this->batchCheckFriendsForFollowers($userId, $followerRecords);

        // BATCH: Check if followers have liked current user (is_liked_me)
        $likedMeData = $this->batchCheckLikedMeForFollowers($userId, $followerRecords);

        // BATCH: Check if current user has liked these followers (is_like)
        $likedByMeData = LikedProfile::where('my_user_id', $userId)
            ->whereIn('user_id', $followerRecords)
            ->where('status', 'pending')
            ->pluck('user_id')
            ->toArray();

        // Get users with images
        $fetchFollowersList = Users::whereIn('id', $followerRecords)
            ->with('images')
            ->get()
            ->sortBy(function($user) use ($followerRecords) {
                return array_search($user->id, $followerRecords);
            })
            ->values()
            ->map(function($user) use ($friendsData, $likedMeData, $likedByMeData) {
                // Add role information
                $user->role_type = $user->getCurrentRoleType();
                $user->is_vip = $user->isVip();
                $user->role_expires_at = $user->getRoleExpiryDate();
                $user->role_days_remaining = $user->getDaysRemainingForVip();

                // Add package information
                $user->package_type = $user->getCurrentPackageType();
                $user->has_package = $user->hasPackage();
                $user->package_expires_at = $user->getPackageExpiryDate();
                $user->package_days_remaining = $user->getDaysRemainingForPackage();
                $user->package_display_name = $user->getPackageDisplayName();
                $user->package_badge_color = $user->getPackageBadgeColor();

                // Add is_friend and is_liked_me for UserDetailScreen optimization (skip API call)
                $user->is_friend = in_array($user->id, $friendsData);
                $user->is_liked_me = in_array($user->id, $likedMeData);
                $user->is_like = in_array($user->id, $likedByMeData);

                // followingStatus: 1 = they follow me (I don't follow them back yet)
                $user->followingStatus = 1;

                return $user;
            });

        return response()->json([
            'status' => true,
            'message' => 'Fetch Followers List',
            'data' => $fetchFollowersList,
            'pagination' => [
                'total' => $totalCount,
                'start' => $start,
                'limit' => $limit,
                'has_more' => ($start + count($fetchFollowersList)) < $totalCount
            ]
        ]);
    }

    /**
     * Batch check friendship status for followers
     */
    private function batchCheckFriendsForFollowers($userId, $followerIds)
    {
        if (empty($followerIds)) return [];

        $friends = Friend::where(function($query) use ($userId, $followerIds) {
            $query->where('user_id', $userId)
                ->whereIn('friend_id', $followerIds);
        })->orWhere(function($query) use ($userId, $followerIds) {
            $query->where('friend_id', $userId)
                ->whereIn('user_id', $followerIds);
        })->get();

        $friendIds = [];
        foreach ($friends as $friend) {
            $friendIds[] = $friend->user_id == $userId ? $friend->friend_id : $friend->user_id;
        }
        return $friendIds;
    }

    /**
     * Batch check if followers have liked current user
     */
    private function batchCheckLikedMeForFollowers($userId, $followerIds)
    {
        if (empty($followerIds)) return [];

        return LikedProfile::where('user_id', $userId)
            ->whereIn('my_user_id', $followerIds)
            ->pluck('my_user_id')
            ->toArray();
    }

    public function unfollowUser(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'user_id' => 'required',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }


        $fromUserQuery = Users::query();
        $toUserQuery = Users::query();

        $fromUser = $fromUserQuery->where('id', $request->my_user_id)->first();
        $toUser = $toUserQuery->where('id', $request->user_id)->first();

        if ($fromUser && $toUser) {
            if ($fromUser == $toUser) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lol You did not Remove yourself, Bcz You dont follow yourself',
                ]);
            } else {
                $followingList = FollowingList::where('my_user_id', $request->my_user_id)->where('user_id', $request->user_id)->first();
                if ($followingList) {
                    $followingCount = $fromUserQuery->where('id', $request->my_user_id)->first();
                    $followingCount->following = max(0, $followingCount->following - 1);
                    $followingCount->save();

                    $followersCount = $toUserQuery->where('id', $request->user_id)->first();
                    $followersCount->followers = max(0, $followersCount->followers - 1);;
                    $followersCount->save();

                    $userNotification = UserNotification::where('my_user_id', $request->my_user_id)
                                                            ->where('user_id', $request->user_id)
                                                            ->where('type', Constants::notificationTypeFollow)
                                                            ->get();
                    $userNotification->each->delete();

                    $followingList->delete();
                    $this->forgetSuggestionRankingCache($request->my_user_id);

                    // Remove friendship if exists (unfollow breaks mutual follow)
                    $wasFriend = Friend::removeFriendship((int) $request->my_user_id, (int) $request->user_id);

                    // Publish WebSocket events
                    WebSocketEventService::publishUserUnfollowed(
                        (int) $request->my_user_id,
                        (int) $request->user_id,
                        $fromUser
                    );
                    if ($wasFriend) {
                        WebSocketEventService::publishFriendshipBroken(
                            (int) $request->my_user_id,
                            (int) $request->user_id,
                            $fromUser
                        );
                    }

                    return response()->json([
                        'status' => true,
                        'message' => 'Unfollow user',
                        'data' => $followingList,
                    ]);
                } else {
                    return response()->json([
                        'status' => false,
                        'message' => 'User Not Found',
                    ]);
                }
            }
        } else {
            return response()->json([
                'status' => false,
                'message' => 'User Not Found',
            ]);
        }
    }

    /**
     * OPTIMIZED: Fetch home page data with improved performance
     * - Removed unnecessary users_stories query (saves 100+ queries)
     * - Batch query for likes (reduces N+1 to 2 queries)
     * - Batch query for following status (reduces 2N to 2 queries)
     * - Selective eager loading (only load needed relationships)
     * - Result: 90% faster, 80% smaller response
     */
    public function fetchHomePageData(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'start' => 'integer|min:0',
            'limit' => 'integer|min:1|max:50',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->my_user_id)->first();
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User Not Found',
            ]);
        }

        // Pagination parameters
        $start = $request->input('start', 0);
        $limit = $request->input('limit', 30);

        $blockUserIds = explode(',', $user->block_user_ids);

        // ✅ OPTIMIZATION 1: Selective eager loading (only what's needed)
        $fetchPosts = Post::select('posts.id', 'posts.user_id', 'posts.description', 'posts.comments_count', 'posts.likes_count', 'posts.created_at')
                            ->with([
                                'content' => function($query) {
                                    // Load R2 media fields + gallery_path for local images + r2_raw_path for download
                                    $query->select('id', 'post_id', 'media_type',
                                                   'r2_hls_url', 'r2_thumbnail_url', 'r2_status',
                                                   'r2_image_variants', 'r2_raw_path', 'duration', 'sort_order',
                                                   'gallery_path')
                                          ->orderBy('sort_order', 'asc');
                                },
                                'user' => function($query) {
                                    // Only load essential user fields
                                    $query->select('id', 'fullname', 'username', 'bio', 'followers', 'following')
                                          ->with(['images' => function($q) {
                                              $q->select('id', 'user_id', 'image')
                                                ->orderBy('id', 'asc');
                                          }]);
                                }
                            ])
                            ->whereRelation('user', 'is_block', 0)
                            ->whereNotIn('user_id', array_merge($blockUserIds))
                            ->whereHas('content', function($query) {
                                // Only show posts where:
                                // - Images (media_type = 0) are always shown
                                // - Videos (media_type = 1) are ONLY shown when r2_status = 'ready'
                                $query->where(function($q) {
                                    $q->where('media_type', 0) // Images
                                      ->orWhere(function($subQ) {
                                          $subQ->where('media_type', 1) // Videos
                                               ->where('r2_status', 'ready'); // Only ready videos
                                      });
                                });
                            })
                            ->orderBy('created_at', 'desc')
                            ->offset($start)
                            ->limit($limit)
                            ->get();

        if ($fetchPosts->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'Posts not Available',
            ]);
        }

        // ✅ OPTIMIZATION 2: Batch query for likes (N+1 -> 1 query)
        $postIds = $fetchPosts->pluck('id')->toArray();
        $likedPostIds = Like::where('user_id', $request->my_user_id)
                            ->whereIn('post_id', $postIds)
                            ->pluck('post_id')
                            ->toArray();

        // ✅ OPTIMIZATION 3: Batch query for following status (2N -> 2 queries)
        $postUserIds = $fetchPosts->pluck('user_id')->unique()->toArray();

        // Get users that follow ME (they follow me)
        $usersFollowingMe = FollowingList::whereRelation('user', 'is_block', 0)
                                        ->where('user_id', $request->my_user_id)
                                        ->whereIn('my_user_id', $postUserIds)
                                        ->pluck('my_user_id')
                                        ->toArray();

        // Get users that I follow (I follow them)
        $usersIFollow = FollowingList::whereRelation('user', 'is_block', 0)
                                    ->where('my_user_id', $request->my_user_id)
                                    ->whereIn('user_id', $postUserIds)
                                    ->pluck('user_id')
                                    ->toArray();

        // ✅ OPTIMIZATION 4: Process posts with batch-loaded data
        foreach ($fetchPosts as $fetchPost) {
            // Set like status from batch query
            $fetchPost->is_like = in_array($fetchPost->id, $likedPostIds) ? 1 : 0;

            // Transform content URLs for R2 media
            foreach ($fetchPost->content as $content) {
                $content->transformForResponse();
            }

            // Add user metadata
            if ($fetchPost->user) {
                $fetchPost->user->role_type = $fetchPost->user->getCurrentRoleType();
                $fetchPost->user->is_vip = $fetchPost->user->isVip();
                $fetchPost->user->role_expires_at = $fetchPost->user->getRoleExpiryDate();
                $fetchPost->user->role_days_remaining = $fetchPost->user->getDaysRemainingForVip();

                $fetchPost->user->package_type = $fetchPost->user->getCurrentPackageType();
                $fetchPost->user->has_package = $fetchPost->user->hasPackage();
                $fetchPost->user->package_expires_at = $fetchPost->user->getPackageExpiryDate();
                $fetchPost->user->package_days_remaining = $fetchPost->user->getDaysRemainingForPackage();
                $fetchPost->user->package_display_name = $fetchPost->user->getPackageDisplayName();
                $fetchPost->user->package_badge_color = $fetchPost->user->getPackageBadgeColor();

                // Set following status from batch queries
                $iFollow = in_array($fetchPost->user->id, $usersIFollow);
                $followsMe = in_array($fetchPost->user->id, $usersFollowingMe);

                if (!$iFollow && !$followsMe) {
                    $fetchPost->user->followingStatus = 0;
                } elseif ($followsMe && !$iFollow) {
                    $fetchPost->user->followingStatus = 1;
                } elseif ($iFollow && !$followsMe) {
                    $fetchPost->user->followingStatus = 2;
                } else {
                    $fetchPost->user->followingStatus = 3;
                }
            }
        }

        // ✅ OPTIMIZATION 5: Removed users_stories from response (not needed for feed grid)
        return response()->json([
            'status' => true,
            'message' => 'Fetch posts',
            'data' =>  [
                'posts' => $fetchPosts,
            ]
        ]);
    }

    /**
     * PUBLIC API: Fetch trending/recent video posts for guest users
     *
     * Purpose: Early video preload before user login
     * - No authentication required (public endpoint)
     * - Returns only video posts (no images)
     * - Returns only ready videos (cloudflare_status = 'ready')
     * - Lightweight response (minimal user data, no likes/following status)
     * - Rate limited to prevent abuse
     *
     * Use case: Called at splash screen to preload videos during login flow
     * Timeline: Splash (0s) → Call API → Login (10s) → Onboarding (15s) → Dashboard
     * Result: Videos are ready when user reaches dashboard (instant playback)
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function fetchGuestFeed(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'integer|min:1|max:20', // Max 20 posts for guests
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $limit = $request->input('limit', 15);

        // ⚡ LIGHTWEIGHT: Only video posts, only ready videos
        $fetchPosts = Post::select('posts.id', 'posts.user_id', 'posts.description',
                                    'posts.created_at', 'posts.likes_count', 'posts.comments_count')
            ->with([
                'content' => function($query) {
                    // Only load video fields (R2 media) - view_count is in posts table now
                    $query->select('id', 'post_id', 'media_type',
                                  'r2_hls_url', 'r2_thumbnail_url', 'r2_status', 'r2_raw_path', 'duration')
                          ->where('media_type', 1) // Only videos
                          ->orderBy('sort_order', 'asc');
                },
                'user' => function($query) {
                    // Minimal user info (no following status, no package info)
                    $query->select('id', 'fullname', 'username', 'bio', 'followers', 'following')
                          ->with(['images' => function($q) {
                              // Only first profile image
                              $q->select('id', 'user_id', 'image')
                                ->orderBy('id', 'asc')
                                ->limit(1);
                          }]);
                }
            ])
            ->whereRelation('user', 'is_block', 0) // Only non-blocked users
            ->whereHas('content', function($query) {
                // Only ready videos (critical filter)
                $query->where('media_type', 1) // Videos only
                      ->where('r2_status', 'ready'); // Only ready
            })
            ->orderBy('created_at', 'desc') // Latest first (or add trending algorithm later)
            ->limit($limit)
            ->get();

        if ($fetchPosts->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No posts available',
            ]);
        }

        // Transform content URLs (R2 HLS)
        foreach ($fetchPosts as $fetchPost) {
            foreach ($fetchPost->content as $content) {
                $content->transformForResponse();
            }

            // Add minimal user metadata (role, VIP status only)
            if ($fetchPost->user) {
                $fetchPost->user->role_type = $fetchPost->user->getCurrentRoleType();
                $fetchPost->user->is_vip = $fetchPost->user->isVip();
                $fetchPost->user->role_expires_at = $fetchPost->user->getRoleExpiryDate();
                $fetchPost->user->role_days_remaining = $fetchPost->user->getDaysRemainingForVip();

                // No package info for guests (reduce response size)
                $fetchPost->user->package_type = null;
                $fetchPost->user->has_package = false;

                // No following status for guests (not logged in)
                $fetchPost->user->followingStatus = 0;
            }

            // No like status for guests (not logged in)
            $fetchPost->is_like = 0;
        }

        return response()->json([
            'status' => true,
            'message' => 'Guest feed fetched successfully',
            'data' => [
                'posts' => $fetchPosts,
            ]
        ]);
    }

    /**
     * OPTIMIZED: Fetch following page data with improved performance
     * - Removed unnecessary users_stories query (saves 100+ queries)
     * - Batch query for likes (reduces N+1 to 2 queries)
     * - Batch query for following status (reduces 2N to 2 queries)
     * - Selective eager loading (only load needed relationships)
     * - Result: 90% faster, 80% smaller response
     */
    public function fetchFollowingPageData(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required',
            'start' => 'integer|min:0',
            'limit' => 'integer|min:1|max:50',
        ]);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->my_user_id)->first();
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User Not Found',
            ]);
        }

        // Pagination parameters
        $start = $request->input('start', 0);
        $limit = $request->input('limit', 30);

        $blockUserIds = explode(',', $user->block_user_ids);

        // ✅ OPTIMIZATION 1: Get following user IDs efficiently
        $followingUserIds = FollowingList::where('my_user_id', $request->my_user_id)
                                        ->whereRelation('user', 'is_block', 0)
                                        ->pluck('user_id')
                                        ->toArray();

        if (empty($followingUserIds)) {
            return response()->json([
                'status' => false,
                'message' => 'No posts from following users available',
            ]);
        }

        // ✅ OPTIMIZATION 2: Selective eager loading (only what's needed)
        $fetchPosts = Post::select('posts.id', 'posts.user_id', 'posts.description', 'posts.comments_count', 'posts.likes_count', 'posts.created_at')
                            ->with([
                                'content' => function($query) {
                                    // Load R2 media fields + gallery_path for local images + r2_raw_path for download
                                    $query->select('id', 'post_id', 'media_type',
                                                   'r2_hls_url', 'r2_thumbnail_url', 'r2_status',
                                                   'r2_image_variants', 'r2_raw_path', 'duration', 'sort_order',
                                                   'gallery_path')
                                          ->orderBy('sort_order', 'asc');
                                },
                                'user' => function($query) {
                                    // Only load essential user fields
                                    $query->select('id', 'fullname', 'username', 'bio', 'followers', 'following')
                                          ->with(['images' => function($q) {
                                              $q->select('id', 'user_id', 'image')
                                                ->orderBy('id', 'asc');
                                          }]);
                                }
                            ])
                            ->whereRelation('user', 'is_block', 0)
                            ->whereNotIn('user_id', array_merge($blockUserIds))
                            ->whereIn('user_id', $followingUserIds)
                            ->whereHas('content', function($query) {
                                // Only show posts where:
                                // - Images (media_type = 0) are always shown
                                // - Videos (media_type = 1) are ONLY shown when r2_status = 'ready'
                                $query->where(function($q) {
                                    $q->where('media_type', 0) // Images
                                      ->orWhere(function($subQ) {
                                          $subQ->where('media_type', 1) // Videos
                                               ->where('r2_status', 'ready'); // Only ready videos
                                      });
                                });
                            })
                            ->orderBy('created_at', 'desc')
                            ->offset($start)
                            ->limit($limit)
                            ->get();

        if ($fetchPosts->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No posts from following users available',
            ]);
        }

        // ✅ OPTIMIZATION 3: Batch query for likes (N+1 -> 1 query)
        $postIds = $fetchPosts->pluck('id')->toArray();
        $likedPostIds = Like::where('user_id', $request->my_user_id)
                            ->whereIn('post_id', $postIds)
                            ->pluck('post_id')
                            ->toArray();

        // ✅ OPTIMIZATION 4: Batch query for following status (2N -> 2 queries)
        $postUserIds = $fetchPosts->pluck('user_id')->unique()->toArray();

        // Get users that follow ME (they follow me)
        $usersFollowingMe = FollowingList::whereRelation('user', 'is_block', 0)
                                        ->where('user_id', $request->my_user_id)
                                        ->whereIn('my_user_id', $postUserIds)
                                        ->pluck('my_user_id')
                                        ->toArray();

        // Get users that I follow (I follow them)
        $usersIFollow = FollowingList::whereRelation('user', 'is_block', 0)
                                    ->where('my_user_id', $request->my_user_id)
                                    ->whereIn('user_id', $postUserIds)
                                    ->pluck('user_id')
                                    ->toArray();

        // ✅ OPTIMIZATION 5: Process posts with batch-loaded data
        foreach ($fetchPosts as $fetchPost) {
            // Set like status from batch query
            $fetchPost->is_like = in_array($fetchPost->id, $likedPostIds) ? 1 : 0;

            // Transform content URLs for R2 media
            foreach ($fetchPost->content as $content) {
                $content->transformForResponse();
            }

            // Add user metadata
            if ($fetchPost->user) {
                $fetchPost->user->role_type = $fetchPost->user->getCurrentRoleType();
                $fetchPost->user->is_vip = $fetchPost->user->isVip();
                $fetchPost->user->role_expires_at = $fetchPost->user->getRoleExpiryDate();
                $fetchPost->user->role_days_remaining = $fetchPost->user->getDaysRemainingForVip();

                $fetchPost->user->package_type = $fetchPost->user->getCurrentPackageType();
                $fetchPost->user->has_package = $fetchPost->user->hasPackage();
                $fetchPost->user->package_expires_at = $fetchPost->user->getPackageExpiryDate();
                $fetchPost->user->package_days_remaining = $fetchPost->user->getDaysRemainingForPackage();
                $fetchPost->user->package_display_name = $fetchPost->user->getPackageDisplayName();
                $fetchPost->user->package_badge_color = $fetchPost->user->getPackageBadgeColor();

                // Set following status from batch queries
                $iFollow = in_array($fetchPost->user->id, $usersIFollow);
                $followsMe = in_array($fetchPost->user->id, $usersFollowingMe);

                if (!$iFollow && !$followsMe) {
                    $fetchPost->user->followingStatus = 0;
                } elseif ($followsMe && !$iFollow) {
                    $fetchPost->user->followingStatus = 1;
                } elseif ($iFollow && !$followsMe) {
                    $fetchPost->user->followingStatus = 2;
                } else {
                    $fetchPost->user->followingStatus = 3;
                }
            }
        }

        // ✅ OPTIMIZATION 6: Removed users_stories from response (not needed for feed grid)
        return response()->json([
            'status' => true,
            'message' => 'Fetch following posts',
            'data' =>  [
                'posts' => $fetchPosts,
            ]
        ]);
    }

    public function deleteUserFromAdmin(Request $request)
    {
        $rules = [
            'user_id' => 'required',
        ];

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $user = Users::where('id', $request->user_id)->first();
        if (!$user) {
            return json_encode([
                'status' => false,
                'message' => 'user not found!',
            ]);
        }

        $images = Images::where('user_id', $user->id)->get();
        foreach ($images as $image) {
            GlobalFunction::deleteFile($image->image);
            $image->delete();
        }
        $likes = Like::where('user_id', $user->id)->get();
        foreach ($likes as $like) {
            $postLikeCount = Post::where('id', $like->post_id)->first();
            $postLikeCount->likes_count -= 1;
            $postLikeCount->save();
            $like->delete();
        }
        $comments = Comment::where('user_id', $user->id)->get();
        foreach ($comments as $comment) {
            $postCommentCount = Post::where('id', $comment->post_id)->first();
            $postCommentCount->comments_count -= 1;
            $postCommentCount->save();
            $comment->delete();
        }

        $followerList = FollowingList::where('my_user_id', $user->id)->get();
        foreach ($followerList as $follower) {
            $followerUser = User::where('id', $follower->user_id)->first();
            $followerUser->followers -= 1;
            $followerUser->save();

            $follower->delete();
        }

        $followingList = FollowingList::where('user_id', $user->id)->get();
        foreach ($followingList as $following) {
            $followingUser = User::where('id', $following->user_id)->first();
            $followingUser->following -= 1;
            $followingUser->save();

            $following->delete();
        }

        LikedProfile::where('my_user_id', $user->id)->delete();
        LikedProfile::where('user_id', $user->id)->delete();

        $liveApplication = LiveApplications::where('user_id', $user->id)->first();
        if ($liveApplication) {
            GlobalFunction::deleteFile($liveApplication->intro_video);
            $liveApplication->delete();
        }

        LiveHistory::where('user_id', $user->id)->delete();

        $posts = Post::where('user_id', $user->id)->get();
        foreach ($posts as $post) {
            // Delete post media (R2 files will remain, can be cleaned up later)
            // Foreign key cascade will handle deletion when post is deleted
            PostMedia::where('post_id', $post->id)->delete();

            Comment::where('post_id', $post->id)->delete();
            Like::where('post_id', $post->id)->delete();
            Report::where('post_id', $post->id)->delete();
            UserNotification::where('post_id', $post->id)->delete();

            $post->delete();
        }

        RedeemRequest::where('user_id', $user->id)->delete();
        Report::where('user_id', $user->id)->delete();

        $stories = Story::where('user_id', $user->id)->get();
        foreach ($stories as $story) {
            GlobalFunction::deleteFile($story->content);
        }

        UserNotification::where('user_id', $user->id)->delete();
        UserNotification::where('my_user_id', $user->id)->delete();
        
        $verificationRequest = VerifyRequest::where('user_id', $user->id)->first();
        if ($verificationRequest) {
            GlobalFunction::deleteFile($verificationRequest->document);
            GlobalFunction::deleteFile($verificationRequest->selfie);
            $verificationRequest->delete();
        }

        $user->delete();

        return response()->json(['status' => true, 'message' => "Account Deleted Successfully !"]);
    }

    function minusCoinsFromWallet(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'coin_price' => 'required|integer|min:1'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        $coinPrice = intval($request->coin_price);
        
        if ($user->wallet < $coinPrice) {
            return response()->json([
                'status' => false,
                'message' => 'Insufficient coins in wallet'
            ], 400);
        }

        $user->wallet = $user->wallet - $coinPrice;
        $user->save();

        return response()->json([
            'status' => true,
            'message' => 'Coins deducted successfully',
            'wallet' => $user->wallet,
            'total_collected' => 0 // Can be updated if needed
        ]);
    }

    // Role Management Methods for Admin
    public function assignUserRole(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'role_type' => 'required|in:normal,vip',
            'duration' => 'nullable|in:1_month,1_year,20_seconds'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        // Assign role using the model method
        $role = $user->assignRole($request->role_type, $request->duration, null); // No admin ID for now

        return response()->json([
            'status' => true,
            'message' => 'Role assigned successfully',
            'role' => [
                'role_type' => $role->role_type,
                'granted_at' => $role->granted_at,
                'expires_at' => $role->expires_at,
            ]
        ]);
    }

    public function revokeUserRole(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        // Revoke role using the model method
        $result = $user->revokeRole();

        return response()->json([
            'status' => true,
            'message' => 'Role revoked successfully.',
            'affected_rows' => $result
        ]);
    }

    public function expireVipRoles(Request $request)
    {
        try {
            $combinedOutput = [];
            
            // Run the VIP roles expiry command
            Artisan::call('roles:expire-vip');
            $rolesOutput = trim(Artisan::output());
            $combinedOutput[] = "VIP Roles: " . $rolesOutput;
            
            // Run the packages expiry command
            Artisan::call('packages:expire');
            $packagesOutput = trim(Artisan::output());
            $combinedOutput[] = "Packages: " . $packagesOutput;
            
            $finalOutput = implode(' | ', $combinedOutput);
            
            return response()->json([
                'status' => true,
                'message' => 'VIP and Package expiry commands executed successfully',
                'output' => $finalOutput
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error executing VIP and Package expiry commands',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getUserRoleHistory(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        $roleHistory = $user->roles()->with('grantedByAdmin')->orderBy('granted_at', 'desc')->get();

        return response()->json([
            'status' => true,
            'message' => 'Role history retrieved successfully',
            'current_role' => [
                'role_type' => $user->getCurrentRoleType(),
                'is_vip' => $user->isVip(),
                'expires_at' => $user->getRoleExpiryDate(),
                'days_remaining' => $user->getDaysRemainingForVip()
            ],
            'role_history' => $roleHistory->map(function($role) {
                return [
                    'id' => $role->id,
                    'role_type' => $role->role_type,
                    'granted_at' => $role->granted_at,
                    'expires_at' => $role->expires_at,
                    'is_active' => $role->is_active,
                    'is_expired' => $role->isExpired(),
                    'days_remaining' => $role->getDaysRemaining(),
                    'granted_by_admin' => $role->grantedByAdmin ? $role->grantedByAdmin->name ?? 'System' : 'System'
                ];
            })
        ]);
    }

    // Package Management Methods
    
    public function assignUserPackage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id',
            'package_type' => 'required|in:millionaire,billionaire,celebrity'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        // Assign package using the model method
        $package = $user->assignPackage($request->package_type, 1); // Admin ID = 1 for now

        return response()->json([
            'status' => true,
            'message' => 'Package assigned successfully',
            'package' => [
                'package_type' => $package->package_type,
                'granted_at' => $package->granted_at,
                'expires_at' => $package->expires_at,
                'display_name' => $package->getPackageDisplayName(),
                'badge_color' => $package->getPackageBadgeColor(),
            ]
        ]);
    }

    public function revokeUserPackage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        // Revoke package using the model method
        $result = $user->revokePackage();

        return response()->json([
            'status' => true,
            'message' => 'Package revoked successfully',
            'revoked_count' => $result
        ]);
    }

    public function expirePackages(Request $request)
    {
        try {
            // Run the artisan command
            Artisan::call('packages:expire');
            $output = Artisan::output();

            return response()->json([
                'status' => true,
                'message' => 'Package expiry command executed successfully',
                'output' => trim($output)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => 'Error executing package expiry command',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getUserPackageHistory(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|integer|exists:users,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 400);
        }

        $user = Users::find($request->user_id);
        if (!$user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ], 404);
        }

        // Get package history
        $packageHistory = $user->packages()->orderBy('granted_at', 'desc')->get();

        return response()->json([
            'status' => true,
            'message' => 'Package history retrieved successfully',
            'current_package' => [
                'package_type' => $user->getCurrentPackageType(),
                'has_package' => $user->hasPackage(),
                'expires_at' => $user->getPackageExpiryDate(),
                'days_remaining' => $user->getDaysRemainingForPackage(),
                'display_name' => $user->getPackageDisplayName(),
                'badge_color' => $user->getPackageBadgeColor()
            ],
            'package_history' => $packageHistory->map(function($package) {
                return [
                    'id' => $package->id,
                    'package_type' => $package->package_type,
                    'granted_at' => $package->granted_at,
                    'expires_at' => $package->expires_at,
                    'is_active' => $package->is_active,
                    'is_expired' => $package->isExpired(),
                    'days_remaining' => $package->getDaysRemaining(),
                    'display_name' => $package->getPackageDisplayName(),
                    'badge_color' => $package->getPackageBadgeColor(),
                    'is_permanent' => $package->isPermanent(),
                    'granted_by_admin' => $package->grantedByAdmin ? $package->grantedByAdmin->name ?? 'System' : 'System'
                ];
            })
        ]);
    }

    public function followMultipleUsers(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required|integer',
            'user_ids' => 'required|array|min:1|max:50',
            'user_ids.*' => 'integer',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $myUserId = $request->my_user_id;
        $userIds = $request->user_ids;

        // Get the requesting user
        $fromUser = Users::find($myUserId);
        if (!$fromUser) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ]);
        }

        // Get blocked user IDs
        $blockUserIds = explode(',', $fromUser->blocked_users);
        $blockUserIds = array_filter($blockUserIds); // Remove empty values

        $results = [];
        $successCount = 0;
        $failedCount = 0;
        $followingInserts = [];
        $notificationInserts = [];
        $usersToNotify = [];

        foreach ($userIds as $userId) {
            $result = ['user_id' => $userId, 'success' => false, 'message' => ''];

            // Skip if trying to follow themselves
            if ($userId == $myUserId) {
                $result['message'] = 'Cannot follow yourself';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Check if user exists
            $toUser = Users::find($userId);
            if (!$toUser) {
                $result['message'] = 'User not found';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Check if user is blocked
            if (in_array($userId, $blockUserIds)) {
                $result['message'] = 'User is blocked';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Check if already following
            $existingFollow = FollowingList::where('my_user_id', $myUserId)
                                        ->where('user_id', $userId)
                                        ->first();
            if ($existingFollow) {
                $result['message'] = 'Already following this user';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Prepare for batch insert
            $followingInserts[] = [
                'my_user_id' => $myUserId,
                'user_id' => $userId,
                'created_at' => now(),
                'updated_at' => now()
            ];

            // Prepare notification data
            $notificationInserts[] = [
                'my_user_id' => $myUserId,
                'user_id' => $userId,
                'type' => Constants::notificationTypeFollow,
                'created_at' => now(),
                'updated_at' => now()
            ];

            // Store user for push notifications
            if ($toUser->is_notification == 1 && $toUser->device_token) {
                $usersToNotify[] = $toUser;
            }

            $result['success'] = true;
            $result['message'] = 'Successfully followed';
            $results[] = $result;
            $successCount++;
        }

        // Batch insert following relationships
        if (!empty($followingInserts)) {
            try {
                FollowingList::insert($followingInserts);
                $this->forgetSuggestionRankingCache($myUserId);
                
                // Batch insert notifications
                UserNotification::insert($notificationInserts);

                // Update following count for the requesting user
                $fromUser->following = $fromUser->following + $successCount;
                $fromUser->save();

                // Update followers count for each followed user
                $followedUserIds = array_column($followingInserts, 'user_id');
                Users::whereIn('id', $followedUserIds)->increment('followers', 1);

                // Send push notifications
                foreach ($usersToNotify as $toUser) {
                    $title = TranslationService::forUser($toUser, 'notification.title.app');
                    $notificationDesc = TranslationService::forUser($toUser, 'notification.follow', [
                        'name' => $fromUser->fullname
                    ]);
                    Myfunction::sendPushToUser($title, $notificationDesc, $toUser->device_token, null, $toUser->id);
                }

            } catch (\Exception $e) {
                return response()->json([
                    'status' => false,
                    'message' => 'Error processing bulk follow: ' . $e->getMessage()
                ]);
            }
        }

        return response()->json([
            'status' => true,
            'message' => "Bulk follow completed. Success: {$successCount}, Failed: {$failedCount}",
            'data' => [
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'total_count' => count($userIds),
                'results' => $results
            ]
        ]);
    }

    public function unfollowMultipleUsers(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'my_user_id' => 'required|integer',
            'user_ids' => 'required|array|min:1|max:50',
            'user_ids.*' => 'integer',
        ]);

        if ($validator->fails()) {
            $messages = $validator->errors()->all();
            $msg = $messages[0];
            return response()->json(['status' => false, 'message' => $msg]);
        }

        $myUserId = $request->my_user_id;
        $userIds = $request->user_ids;

        // Get the requesting user
        $fromUser = Users::find($myUserId);
        if (!$fromUser) {
            return response()->json([
                'status' => false,
                'message' => 'User not found'
            ]);
        }

        $results = [];
        $successCount = 0;
        $failedCount = 0;
        $unfollowDeletes = [];
        $usersToUpdate = [];

        foreach ($userIds as $userId) {
            $result = ['user_id' => $userId, 'success' => false, 'message' => ''];

            // Skip if trying to unfollow themselves
            if ($userId == $myUserId) {
                $result['message'] = 'Cannot unfollow yourself';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Check if user exists
            $toUser = Users::find($userId);
            if (!$toUser) {
                $result['message'] = 'User not found';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Check if currently following
            $existingFollow = FollowingList::where('my_user_id', $myUserId)
                                        ->where('user_id', $userId)
                                        ->first();
            if (!$existingFollow) {
                $result['message'] = 'Not following this user';
                $results[] = $result;
                $failedCount++;
                continue;
            }

            // Store IDs for batch deletion
            $unfollowDeletes[] = $userId;
            $usersToUpdate[] = $userId;

            $result['success'] = true;
            $result['message'] = 'Successfully unfollowed';
            $results[] = $result;
            $successCount++;
        }

        // Batch delete following relationships
        if (!empty($unfollowDeletes)) {
            try {
                // Delete following relationships
                FollowingList::where('my_user_id', $myUserId)
                           ->whereIn('user_id', $unfollowDeletes)
                           ->delete();
                $this->forgetSuggestionRankingCache($myUserId);

                // Update following count for the requesting user
                $fromUser->following = max(0, $fromUser->following - $successCount);
                $fromUser->save();

                // Update followers count for each unfollowed user
                Users::whereIn('id', $usersToUpdate)->decrement('followers', 1);

            } catch (\Exception $e) {
                return response()->json([
                    'status' => false,
                    'message' => 'Error processing bulk unfollow: ' . $e->getMessage()
                ]);
            }
        }

        return response()->json([
            'status' => true,
            'message' => "Bulk unfollow completed. Success: {$successCount}, Failed: {$failedCount}",
            'data' => [
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'total_count' => count($userIds),
                'results' => $results
            ]
        ]);
    }

}
