<?php

namespace App\Http\Controllers\ClientCare;

use App\Http\Controllers\Controller;
use App\Models\ClientCare\Attachment;
use App\Models\ClientCare\Callback;
use App\Models\ClientCare\Client;
use App\Models\ClientCare\ClientRequest;
use Illuminate\Http\Request;
use App\Models\ClientCare\Hospital;
use App\Models\ClientCare\DoctorsClinics;
use App\Models\ClientCare\Doctor;
use App\Models\ClientCare\Masterlist;
use App\Services\SendingEmail;
use App\Models\ClientCare\Complaint;
use App\Models\ClientCare\RemainingTbl;
use App\Models\ClientCare\RemainingTblLogs;
use App\Models\ClientCare\CompanyComplaintExcluded;
use App\Http\Controllers\Loa\GenerateLoaController;
use App\Http\Controllers\NotificationController;
use App\Models\ClientCare\AppLoaMonitor;
use App\Models\ClientCare\CompanyV2;
use App\Models\ClientCare\LoaInTransit;
use App\Models\ClientCare\ClientErrorLogs;
use App\Models\ClientCare\ClientFollowUpRequest;
use App\Models\HrUsers;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Vinkla\Hashids\Facades\Hashids;

use function PHPSTORM_META\type;

class DesktopClientRequestController extends Controller
{
    //

    public function searchHospital(Request $request){
        $accepteloa = $request->accepteloa;

        if($accepteloa == "true"){
            $request = Hospital::where('status', 1)
                        ->where('name', 'like', '%' . $request->search . '%')
                        ->where('accept_eloa', 1)
                        ->orderBy('name', 'ASC')
                        ->limit(100)
                        ->get(['id', 'name', 'add1 as address', 'city', 'state', 'email1', 'email2', 'accept_eloa', 'hosp_code']);
        }else{
            $request = Hospital::where('status', 1)

            ->where('name', 'like', '%' . $request->search . '%')

            ->orderBy('name', 'ASC')

            ->limit(100)

            ->get(['id', 'name', 'add1 as address', 'city', 'state', 'email1', 'email2', 'accept_eloa', 'hosp_code']);
        }

        return $request;

    }

    public function searchDoctor(Request $request){

        $docs = $this->Links($request->hospitalid);



        $request = Doctor::where('status', 1)

        ->whereIn('id', $docs)

        ->where(function ($query) use ($request) {

            $query->orWhere('first', 'like', '%' . $request->search . '%')

            ->orWhere('last', 'like', '%' . $request->search . '%')

            ->orWhere('specialization', 'like', '%' . $request->search . '%');

        })

        ->orderBy('last', 'ASC')

        ->orderBy('first', 'ASC')

        ->limit(100)

        ->get(['id', 'first', 'last', 'specialization']);



        return $request;

    }

    public function Links($hospitalid){

        $request = DoctorsClinics::where('status', 1)

        ->where('hospital_id', $hospitalid)

        ->get(['doctors_id']);



        return $request;

    }

    public function submitRequestConsultation(Request $request){

        set_time_limit(600);

        // Optionals
        $alt_email = $request->alt_email;
        $contact = $request->contact;
        //Note
        $provider_remarks = $request->provider_remarks;

        $dob = $request->dob;
        $email = $request->email;
        $loaType = $request->loaType;
        $patientType = $request->patientType;
        $providerEmail2 = $request->providerEmail2;
        $verificationDetailsType = $request->verificationDetailsType;
        $employeeFirstName = $request->employeeFirstName;
        $employeeLastName = $request->employeeLastName;


        $erCardNumber = $request->erCardNumber;
        $patientFirstName = $request->patientFirstName;
        $patientLastName = $request->patientLastName;

        $cceId = isset($request->cceId) ? Hashids::decode($request->cceId)[0] : null;

        $platform = $request->input('platform');

        $allowed_platform = ['viber', 'onsite-admum', 'onsite-petrn', 'onsite-spc', 'onsite-mitsu', 'onsite-pswri', 'mobile'];

        $allowed_platform_company = [
            'admum' => ['ADMUM', 'ADMUP', 'ADMUS', 'AMPC'],
            'petrn' => ['PETRN'],
            'spc' => ['SPC', 'SAACP', 'SAJMR', 'SSADI', 'SDMSC', 'SPSC'],
            'mitsu' => ['MITSU'],
            'pswri' => ['PSWRI', 'PSWRD'],
        ];

        $platform_company_name = [
            'admum' => 'Ateneo De Manila University',
            'petrn' => 'Petron Corporate',
            'spc' => 'Sumifru Corporation',
            'mitsu' => 'Mitsubishi Motors',
            'pswri' => 'Philippine Spring Water Resources'
        ];


        $now = Carbon::now();

        $isWeekday = $now->isWeekday() ? 1 : 0;

        $ref_no = strtotime("now");

        // this will check if the company isUpload or not


        if($verificationDetailsType === 'insurance'){
            $findPatient = Masterlist::where('member_id', strtoupper($erCardNumber))
                                        ->where('birth_date', $dob)
                                        ->first();
        }else{
            $findPatient = Masterlist::where('last_name', strtoupper($patientLastName))
                                    ->where('first_name', strtoupper($patientFirstName))
                                    ->where('birth_date', $dob)
                                    ->first();
        }


        $errorData = [
            'dependent_dob' => $patientType == "dependent" ? $dob : null,
            'dependent_first_name' => $patientType == "dependent" ? $patientFirstName : null,
            'dependent_last_name' => $patientType == "dependent" ? $patientLastName : null,
            'dependent_member_id' => $patientType == "dependent" ? $erCardNumber : null,
            'dob' => $patientType == "employee" ? $dob : null,
            'first_name' => $patientType == "employee" ? $patientFirstName : strtoupper($employeeFirstName),
            'is_dependent' => $patientType == "dependent" ? 1 : null,
            'last_name' => $patientType == "employee" ? $patientLastName : strtoupper($employeeLastName),
            'member_id' => $patientType == 'employee' ? $erCardNumber : null,
            'provider_remarks' => $provider_remarks,
            'request_type' => 1
        ];

        // Check if the param platform is allowed
        if(isset($platform)){
            if(!in_array($platform, $allowed_platform)){

                $platform = [
                    'platform_value' => $platform
                ];

                $errorData = array_merge($errorData, $platform);

                ClientErrorLogs::create($errorData);
                return response()->json([
                    'message' => "Invalid platform"
                ], 404);
            }

            if(!in_array($platform, ['viber', 'mobile'])){
                $company_code = explode('-', $platform)[1];

                if(!in_array($findPatient->company_code, $allowed_platform_company[$company_code])){

                    $company_name = $platform_company_name[$company_code];
                    return response()->json([
                        'message' => "LOA issuance for this system is limited to $company_name members"
                    ], 404);
                }


            }
        }





        // Validate if we find the patient
        if(!$findPatient){

            $error_data = ClientErrorLogs::create($errorData);

            return response()->json([
                'message' => "Cannot find the patient",
                'error_data' => $error_data
            ], 404);
        }

        // Validate if the patient is dependent but it doesn't select "Patient is Dependent"
        if($findPatient->relation != "EMPLOYEE" && $patientType != "dependent"){
            return response()->json([
                'message' => "Selected patient is an dependent."
            ], 404);
        }

        if($findPatient->relation == "EMPLOYEE" && $patientType == "dependent"){
            return response()->json([
                'message' => "Selected patient is an employee."
            ], 404);
        }

        $today = Carbon::today();
        $incepto = Carbon::parse($findPatient->incepto)->startOfDay();

        if ($today->greaterThan($incepto)) {
            return response()->json([
                'message' => 'Your policy has already expired',
            ], 404);
        }

        $isWeekdayCompany = CompanyV2::where('corporate_compcode', $findPatient->company_code)
            ->where('isWeekday', 1)
            ->exists();

        if ($isWeekdayCompany && $isWeekday === 1) {
            return response()->json([
                'message' => "Please refer to your HR"
            ], 404);
        }

        if(isset($request->provider) && $request->provider != 'undefined'){
            $provider = explode('--', $request->provider);

            $hospital = explode('||', $provider[0]);
            $provider_id = $hospital[0];
            $provider_name = $hospital[1];

            $provider_exclusion = explode('++', $provider_name);
            $provider_name_exclusion = $provider_exclusion[0];

            $doctor = explode('||', $provider[1]);
            $doctor_id = $doctor[0];
            $doctor_name = $doctor[1];

            Log::info($provider_name);



            // Find Hospcode in sync
            $hospcode = Hospital::where('id', $provider_id)
                                ->where('status', 1)
                                ->first();
            // Check hospital exclusion
            if(!empty($provider)){
                if (!is_null($hospcode->hosp_code)) {
                    $hospitalExclusion = CompanyComplaintExcluded::where('compcode', $findPatient->company_code)
                                        ->where('hospcode', $hospcode->hosp_code)
                                        ->first();

                    $allowMMCException = (
                        $findPatient->member_id === "APHIX00153" &&
                        $hospcode->hosp_code === "MMC"
                    );

                    $abivaAllowedTMCClinicsOnly = (
                        $findPatient->company_code === "APHI" &&
                        $hospcode->hosp_code === "TMC" &&
                        $hospcode->classification === 2
                    );

                    // SUMIFRU PLAN 4 AND 5 DEPENDENTS ACCESS FOR HEALTHWAY AND SAINT LUKES GLOBAL ONLY
                    // TAKE NOTE: THIS HOSPITAL EXCLUSION IS HARDCODE, IT IS NOT INDICATED IN HOSPITAL EXCLUSION TABLE BECAUSE IT IS FOR DEPENDENTS ONLY
                    $saintLukesGlobalId = 306;
                    $sumifruPlans = [4, 5];
                    $sumifruSubgroups = ['SSADI', 'SPSC', 'SPC', 'SDMSC', 'SAJMR', 'SAACP'];
                    $isSumifru = in_array($findPatient->company_code, $sumifruSubgroups);
                    $isRestrictedHospital = (
                        $hospcode->hosp_code == 'HLTHWY' ||
                        $hospcode->id == $saintLukesGlobalId
                    );
                    $isDependent = $patientType == 'dependent';
                    $isAllowedPlan = in_array($findPatient->plan, $sumifruPlans);
                    $allowedSumifruDependents = (
                        $isSumifru &&
                        $isRestrictedHospital &&
                        $isDependent &&
                        $isAllowedPlan
                    );
                    if (
                        $isSumifru &&
                        $isRestrictedHospital &&
                        $isDependent &&
                        !$isAllowedPlan
                    ) {
                        return response()->json([
                            'message' => "$provider_name_exclusion is excluded from your policy."
                        ], 403);
                    }



                    if (!$allowMMCException && !$abivaAllowedTMCClinicsOnly && !$allowedSumifruDependents) {

                        if(isset($hospitalExclusion->plan)) {
                            $plan = explode(',', $hospitalExclusion->plan);

                            $custom_company_code = ['PAGS'];

                            // Check if the plan of patient is included in hospital exclusion
                            // Also, check if the companies hospital exclusion is specific by targeting the specific hospital ID

                            if (
                                (in_array($findPatient->plan, $plan) && isset($findPatient->plan) && !in_array($findPatient->company_code, $custom_company_code))
                                ||($findPatient->company_code == 'PAGS' && $provider_id == 39)
                            ) {
                                return response()->json([
                                    'message' => "$provider_name_exclusion is excluded from your policy."
                                ], 404);
                            }

                        } elseif(!empty($hospitalExclusion)) {

                            if($findPatient->company_code == "PETRN"){
                                return response()->json([
                                    'message' => "$provider_name_exclusion is excluded from your policy. Kindly refer to your onsite officer if you have additional inquiries"
                                ], 404);
                            }

                            return response()->json([
                                'message' => "$provider_name_exclusion is excluded from your policy."
                            ], 404);
                        }
                    }


                }
            }else{
                return response()->json([
                    'message' => "Provider is inactive"
                ], 404);
            }

            // It supposed to be not null




        }else{

            return response()->json([
                'message' => "Hospital Error"
            ], 404);

        }

        $petrn_plan = [01,02,03,04];

        // PETRON EXCLUSION IN CHSI
        if(isset($findPatient)){
            if($findPatient->company_code == "PETRN" && in_array($findPatient->plan, $petrn_plan) && $provider_id == 1608){
                return response()->json([
                    'message' => 'This provider is excluded to your plan.'
                ], 404);
            }
        }

        // COST CODE COMPANY

        $costcode_companies = ['ARTSA', 'ARTHA', 'AFRYP'];

        if(in_array($findPatient->company_code, $costcode_companies)){
            $company = CompanyV2::where('prefix_compcode', $findPatient->cost_code)->first();
        }else{
            $company = CompanyV2::where('prefix_compcode', $findPatient->company_code)->first();
        }

        $compcode = CompanyV2::where('corporate_compcode', $findPatient->company_code)
                            ->orWhere('prefix_compcode', $findPatient->company_code)
                            ->first();

        // Consultation temporary hold
        if($compcode && $compcode->isConsultationonhold){
            return response()->json([
                'message' => 'Temporarily onhold, please consult with your HR.'
            ], 404);
        }


        if($compcode){
            if($compcode->isSuspend){
                return response()->json([
                    'message' => "Your account is currently on hold, access to Client Care Portal is temporarily unavailable."
                ], 404);
            }
        }


        // Check also company v2 company_compcode if exist, if exists then the isUpload = false, then if not exists, the isUpload = true
        $company_compcode_checker = CompanyV2::where('corporate_compcode', $findPatient->company_code)->first();
        $isUpload = true;
        $is2in1 = false;
        if(isset($company_compcode_checker) || isset($company)){
            $isUpload = false;
        }

        if((isset($company) && $company->is2in1) || (isset($company_compcode_checker) && $company_compcode_checker->is2in1)){
            $is2in1 = true;
        }




        $isHrCompany = CompanyV2::where('corporate_compcode', $findPatient->company_code)
            ->where('isHR', 1)
            ->exists();

        // Dynamic HR notification recipients based on company code
        $hrUsers = HrUsers::where('comp_code', $findPatient->company_code)->get();
        $hrEmails = $hrUsers->pluck('email')->filter()->values()->toArray();
        $hrContacts = $hrUsers->pluck('contact_number')->filter()->values()->toArray();

        $loa_status = "Pending Approval";
        $remaining = RemainingTbl::where('uniquecode', $findPatient->member_id)->first();

        if (!$remaining) {

            // Check if member exists in logs, if not add it
            RemainingTblLogs::firstOrCreate([
                'member_id' => $findPatient->member_id
            ]);

        } else {

            // Decrement only if allow is greater than 0
            if ($remaining->allow > 0) {
                RemainingTbl::where('uniquecode', $findPatient->member_id)
                    ->where('allow', '>', 0)
                    ->decrement('allow');
            }

        }

        // Check if the complaint is excluded in company
        $exclusionComplaintChecker = $this->ExclusionComplaintCompany($findPatient->company_code, $request->complaint);


        // Check if remaining, exclusion and complaint requirements are satisfied
        $inscode = $findPatient->empcode;
        $compcode = $findPatient->company_code;
        $policy = $company->policy ?? "2024-11-1";
        $status = [1, 4];
        $types = ['outpatient', 'laboratory', 'consultation'];
        $fullname = "{$findPatient->last_name}, {$findPatient->first_name}";
        $totalRemaining = 0;
        $isComplaintHasApproved = false;
        $complaints = [];

        $loafiles = LoaInTransit::where('patient_name', 'like', "%$fullname%")
                                    ->whereIn('status', $status)
                                    ->where(function ($q) use ($types) {
                                        foreach ($types as $type) {
                                            $q->orWhere('type', 'like', "%$type%");
                                        }
                                    })
                                    // This is supposed to be benefit_type->policy
                                    ->where('date', '>=', $policy)
                                    ->orderBy('id', 'desc')
                                    ->get();

        $claims = AppLoaMonitor::where('compcode', $compcode)
                                ->where('inscode', $inscode)
                                ->get();


        if(count($claims) > count($loafiles)){
            $totalRemaining = 0;
        }else{
            $totalLoaTransitClaims = count($loafiles) - count($claims);
            $totalRemaining = !$remaining ? 0 - $totalLoaTransitClaims : $remaining->allow - $totalLoaTransitClaims;
        }

        if(isset($request->complaint)){
            foreach($request->complaint as $complaint){
                $nValue = strtoupper($complaint['label']);
                $complaints[] = $nValue;
                $check = Complaint::where('title', 'like', $nValue)
                                    ->where('is_status', 1)
                                    ->get();
                if(!count($check) == 0){
                    $isComplaintHasApproved = true;
                }
            }

            $complaints = implode(', ', $complaints);
        }
        // Validate if the remaining, complaint excluded and complaint approved is valid
        if($totalRemaining >= 1 && $isComplaintHasApproved == 1 && $exclusionComplaintChecker == 0){
            if (!empty($company)) {
                // If the company isAuto = 1 and it's HR, it will first create a request then the HR Approval logic will handle the auto LOA generation
                if ($isHrCompany && $company->isAuto == 1){
                    // Log::info('isHr company && company_is auto');
                    $patient_name = $findPatient->last_name . ", " . $findPatient->first_name;
                    $employee_name = $employeeLastName . ", " . $employeeFirstName;
                    $hospital_name = explode('++', $provider_name)[0];
                    $doctname = explode('++', $doctor_name)[0];
                    $doctname = $doctname == ", " ? "" : $doctname;

                    $clientData = [
                        'request_type' => 1,
                        'reference_number' => $ref_no,
                        'email' => $email,
                        'alt_email' => $alt_email,
                        'contact' => $contact,
                        'company_code' => $findPatient->company_code,
                        'member_id' => $patientType == 'employee' ? $findPatient->member_id : null,
                        'first_name' => $patientType == "employee" ? $findPatient->first_name : strtoupper($employeeFirstName),
                        'last_name' => $patientType == "employee" ? $findPatient->last_name : strtoupper($employeeLastName),
                        'dob' => $patientType == "employee" ? $dob : null,
                        'is_dependent' => $patientType == "dependent" ? 1 : null,
                        'dependent_member_id' => $patientType == "dependent" ? $findPatient->member_id : null,
                        'dependent_first_name' => $patientType == "dependent" ? $findPatient->first_name : null,
                        'dependent_last_name' => $patientType == "dependent" ? $findPatient->last_name : null,
                        'dependent_dob' => $patientType == "dependent" ? $dob : null,
                        'provider_remarks' => $provider_remarks,
                        'status' => 12,
                        'platform' => 'hr',
                        'provider_email2' => $providerEmail2,
                        'remaining' => !$remaining ? null : $remaining->allow,
                    ];

                    $client = Client::create($clientData);
                    $complaint = $this->CheckComplaint($request->complaint, $client);

                    $clientRequestData = [
                        'client_id' => $client->id,
                        'member_id' => $findPatient->member_id,
                        'provider_id' => $provider_id,
                        'provider' => $provider_name,
                        'doctor_id' => $doctor_id,
                        'doctor_name' => $doctor_name,
                        'loa_type' => $loaType,
                        'complaint' => $complaint,
                        'loa_status' => 'Pending Approval',
                        'is_excluded' => $exclusionComplaintChecker,
                        'is_auto' => 1,
                        'isUpload' => $isUpload,
                        'is2in1' => $is2in1
                    ];

                    $callback = ['client_id' => $client->id, 'failed_count' => 0];

                    ClientRequest::create($clientRequestData);
                    Callback::create($callback);

                    $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                    : $client->first_name . ' ' . $client->last_name;
                    $time = "15 - 30";

                    $sendEmail = $this->SendEmail($patientName, $time, $client->reference_number, $client->email);
                    if($client->alt_email){
                        $this->SendEmail($patientName, $time, $client->reference_number, $client->alt_email);
                    }
                    if($sendEmail){

                        if($client->contact){
                            $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                                        : $client->first_name . ' ' . $client->last_name;
                            $sms =
                            "From Lacson & Lacson:\n\nHi $patientName,\n\nYour request have successfully approved.\n\nYour reference number is $client->reference_number";
                            $this->SendSMS($client->contact, $sms);
                        }

                        $bodyHR = array(
                            'body' => view('send-hr-notification-request', [
                                'name' => $patient_name,
                            ]),
                        );

                        foreach ($hrEmails as $hrEmail) {
                            $sent = (new NotificationController)->EncryptedPDFMailNotification($employee_name, $hrEmail, $bodyHR);
                            if ($sent) {
                                $sendHrEmail = true;
                            }
                        }

                        // if ($findPatient->company_code === 'KOOLR') {
                        //     (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'hrd@koolerindustries.com', $bodyHR);
                        // }

                        if($findPatient->corporate_compcode === 'HCHNI') {
                            (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'grace.guevarra@halcyonmarine.com.ph', $bodyHR);
                        }

                        if ($findPatient->company_code === 'TEST') {
                            (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'loaapproval@yopmail.com', $bodyHR);
                        }

                        if ($sendHrEmail) {
                            $smsMessage = "From Lacson & Lacson:\n\nHi HR,\n\nMember " . ucwords(strtolower($patient_name)) . " is requesting LOA. Kindly proceed to the LLIBI HR Portal for approval.\n\nReference: {$client->reference_number}";
                            $this->SendSMS('09176527739', $smsMessage);
                            foreach ($hrContacts as $contactNum) {
                                $this->SendSMS($contactNum, $smsMessage);
                            }
                        }
                    }
                    return response()->json([
                        'refno' => $client->reference_number,
                        'isAuto' => true,
                        'isHr' => true
                    ], 201);
                }
                // If the company isAuto = 1 but it's not HR, it will directly generate the LOA without waiting for HR Approval
                else if($company->isAuto == 1){
                    $hospital_name = explode('++', $provider_name);
                    $hospital_name = $hospital_name[0];

                    $doctname = explode('++', $doctor_name);
                    $doctname = $doctname[0] == ", " ? "" : $doctname[0];

                    $loa_status = "Approved";

                    $generateLoa = new GenerateLoaController();
                    $result = $generateLoa->LOAGenerate(
                                                            $company->corporate_compcode,
                                                            $company->company_id_from_corporate,
                                                            $employeeLastName . ", " . $employeeFirstName,
                                                            $findPatient->last_name . ", " . $findPatient->first_name,
                                                            $patientType,
                                                            $findPatient->company_name,
                                                            $hospital_name,
                                                            $doctname,
                                                            $complaints,
                                                        );

                    $loa_number = $result['document_number'];
                    $attachment = $result['attachment'];
                    $patient_name = $findPatient->last_name . ", " . $findPatient->first_name;
                    $employee_name = $employeeLastName . ", " . $employeeFirstName;

                    $clientData = [
                        'request_type' => 1,
                        'reference_number' => $ref_no,
                        'email' => $email,
                        'alt_email' => $alt_email,
                        'contact' => $contact,
                        'company_code' => $findPatient->company_code,
                        'member_id' => $patientType == 'employee' ? $findPatient->member_id : null,
                        'first_name' => $patientType == "employee" ? $findPatient->first_name : strtoupper($employeeFirstName),
                        'last_name' => $patientType == "employee" ? $findPatient->last_name : strtoupper($employeeLastName),
                        'dob' => $patientType == "employee" ? $dob : null,
                        'is_dependent' => $patientType == "dependent" ? 1 : null,
                        'dependent_member_id' => $patientType == "dependent" ? $findPatient->member_id : null,
                        'dependent_first_name' => $patientType == "dependent" ? $findPatient->first_name : null,
                        'dependent_last_name' => $patientType == "dependent" ? $findPatient->last_name : null,
                        'dependent_dob' => $patientType == "dependent" ? $dob : null,
                        'provider_remarks' => $provider_remarks,
                        'status' => 11,
                        'provider_email2' => $providerEmail2,
                        'remaining' => !$remaining ? null : $remaining->allow,
                        'platform' => $cceId ? 'cce-request' : ($platform ? $platform : null),
                    ];

                    $client = Client::create($clientData);
                    $complaint = $this->CheckComplaint($request->complaint, $client);

                    $clientRequestData = [
                        'client_id' => $client->id,
                        'member_id' => $findPatient->member_id,
                        'provider_id' => $provider_id,
                        'provider' => $provider_name,
                        'doctor_id' => $doctor_id,
                        'doctor_name' => $doctor_name,
                        'loa_type' => $loaType,
                        'complaint' => $complaint,
                        'loa_status' => $loa_status,
                        'is_excluded' => $exclusionComplaintChecker,
                        'loa_number' => $loa_number,
                        'loa_attachment' => env('DO_LLIBI_CDN_ENDPOINT') . '/loa/generated/' . $loa_number,
                        'user_id_request' => $cceId,
                        'isUpload' => $isUpload,
                        'is2in1' => $is2in1
                    ];

                    $callback = [
                        'client_id' => $client->id,
                        'failed_count' => 0
                    ];

                    ClientRequest::create($clientRequestData);
                    Callback::create($callback);


                    $hospital = Hospital::where('id', $provider_id)->first();
                    $accept_eloa = $hospital->accept_eloa;

                    if($accept_eloa){
                        $statusRemarks = 'Your LOA request has been approved. Your LOA Number is ' . '<b>'. $loa_number . '</b>' . '. '. '<br /><br />' .'You may print a copy of your LOA and present it to the accredited provider upon availment or you may present your (1) ER card or (2) LOA number together with any valid government ID as this provider now accepts e-LOA';
                    }else{
                        $statusRemarks = 'Your LOA request has been approved. Your LOA Number is ' . '<b>'. $loa_number . '</b>' . '. '. '<br /><br />' .'Please print a copy of your LOA and present it to the accredited provider upon availment.';
                    }

                    $homepage = "https://admin.portal.llibi.app";

                    $feedbackUrl = $homepage . '/feedback/?q=' . Str::random(64)
                        . '&rid=' . $client->id
                        . '&compcode=' . $findPatient->company_code
                        . '&memid=' . $findPatient->member_id
                        . '&reqstat=' . $client->status;

                    $feedbackLink = '
                    <div>
                        We value your feedback: <a href="'.$feedbackUrl.'">Please click here</a>
                    </div>
                    <div>
                        <a href="'.$feedbackUrl.'">
                        <img src="https://llibi-storage.sgp1.cdn.digitaloceanspaces.com/Self-service/Images/ccportal_1.jpg" alt="Feedback Icon" width="300">
                        </a>
                    </div>
                    <br /><br />';

                    $body = array(
                        'body' => view('send-request-loa', [
                            'name' =>  $patientType == "employee" ? strtoupper($patient_name) : strtoupper($employee_name),
                            'dependent' => $patientType == "employee" ? null : $patient_name,
                            'statusRemarks' => $statusRemarks,
                            'is_accept_eloa' => $accept_eloa,
                            'ref' => $ref_no,
                            'feedbackLink' => $feedbackLink,
                        ]),
                        'attachment' => $attachment
                    );

                    $sendEmail = (new NotificationController)->EncryptedPDFMailNotification($patient_name, $email, $body);

                    if(isset($alt_email)){
                        (new NotificationController)->EncryptedPDFMailNotification($patient_name, $alt_email, $body);
                    }

                    if($sendEmail){

                        if($client->contact){
                            $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                                        : $client->first_name . ' ' . $client->last_name;
                            $sms =
                            "From Lacson & Lacson:\n\nHi $patientName,\n\nYour request have successfully approved.\n\nYour reference number is $client->reference_number";
                            $this->SendSMS($client->contact, $sms);
                        }

                    return response()->json([
                        'isAuto' => true
                    ], 201);

                    } else
                    {
                        return response()->json([
                            'error' => "Error in generating LOA"
                        ]);
                    }
                }
            }
        }

        // Log::info('hr company only');

        // If the company isAuto = 0, it will just create a normal request and wait for CCE's approval
        $clientData = [
            'request_type' => 1,
            'reference_number' => $ref_no,
            'email' => $email,
            'alt_email' => $alt_email,
            'contact' => $contact,
            'company_code' => $findPatient->company_code,
            'member_id' => $patientType == 'employee' ? $findPatient->member_id : null,
            'first_name' => $patientType == "employee" ? $findPatient->first_name : strtoupper($employeeFirstName),
            'last_name' => $patientType == "employee" ? $findPatient->last_name : strtoupper($employeeLastName),
            'dob' => $patientType == "employee" ? $dob : null,
            'is_dependent' => $patientType == "dependent" ? 1 : null,
            'dependent_member_id' => $patientType == "dependent" ? $findPatient->member_id : null,
            'dependent_first_name' => $patientType == "dependent" ? $findPatient->first_name : null,
            'dependent_last_name' => $patientType == "dependent" ? $findPatient->last_name : null,
            'dependent_dob' => $patientType == "dependent" ? $dob : null,
            'status' => $isHrCompany ? 12 : 2,
            'platform' => $isHrCompany ? 'hr' : ($cceId ? 'cce-request' : ($platform ? $platform : null)),
            'provider_remarks' => $provider_remarks,
            'provider_email2' => $providerEmail2,
            'remaining' => !$remaining ? null : $remaining->allow
        ];

        $client = Client::create($clientData);

        $complaint = $this->CheckComplaint($request->complaint, $client);

        $clientRequestData = [
            'client_id' => $client->id,
            'member_id' => $findPatient->member_id,
            'provider_id' => $provider_id,
            'provider' => $provider_name,
            'doctor_id' => $doctor_id,
            'doctor_name' => $doctor_name,
            'loa_type' => $loaType,
            'complaint' => $complaint,
            'loa_status' => $loa_status,
            'is_excluded' => $exclusionComplaintChecker,
            'user_id_request' => $cceId,
            'isUpload' => $isUpload,
            'is2in1' => $is2in1
        ];

        $callback = [
            'client_id' => $client->id,
            'failed_count' => 0
        ];

        ClientRequest::create($clientRequestData);
        Callback::create($callback);



        $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                    : $client->first_name . ' ' . $client->last_name;
        $time = "15 - 30";

        $this->SendEmail($patientName, $time, $client->reference_number, $client->email);
        if($client->alt_email){
            $this->SendEmail($patientName, $time, $client->reference_number, $client->alt_email);
        }

        if($client->contact){

            $sms =
            "From Lacson & Lacson:\n\nHi $patientName,\n\nYou have successfully submitted your request for LOA.\n\nOur Client Care will respond to your request within $time minutes.\n\nYour reference number is $client->reference_number\n\nThis is an auto-generated SMS. Doesn’t support replies and calls.";

            $this->SendSMS($client->contact, $sms);
        }

        // If it's an HR company, it will send notification to HR for approval and also send SMS to HR
        if ($isHrCompany) {
            $patient_name = $findPatient->last_name . ", " . $findPatient->first_name;
            $employee_name = $employeeLastName . ", " . $employeeFirstName;

            $bodyHR = array(
                'body' => view('send-hr-notification-request', [
                    'name' => $patient_name
                ]),
            );
            $sendHrEmail = false;

            foreach ($hrEmails as $hrEmail) {
                $sent = (new NotificationController)->EncryptedPDFMailNotification($employee_name, $hrEmail, $bodyHR);
                if ($sent) {
                    $sendHrEmail = true;
                }
            }

            // if ($findPatient->company_code === 'KOOLR') {
            //     (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'hrd@koolerindustries.com', $bodyHR);
            // }

            if($findPatient->corporate_compcode === 'HCHNI') {
                (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'grace.guevarra@halcyonmarine.com.ph', $bodyHR);
            }

            if ($findPatient->company_code === 'TEST') {
                (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'loaapproval@yopmail.com', $bodyHR);
            }

            if ($sendHrEmail) {
                $smsMessage = "From Lacson & Lacson:\n\nHi HR,\n\nMember " . ucwords(strtolower($patient_name)) . " is requesting LOA. Kindly proceed to the LLIBI HR Portal for approval.";
                $this->SendSMS('09176527739', $smsMessage);
                foreach ($hrContacts as $contactNum) {
                    $this->SendSMS($contactNum, $smsMessage);
                }
            }
        }

        return response()->json([
            'refno' => $client->reference_number,
            'isAuto' => false
        ], 201);
    }

    public function submitRequestLaboratory(Request $request){
        $alt_email = $request->alt_email;
        $contact = $request->contact;

        $dob = $request->dob;
        $email = $request->email;
        $loaType = $request->loaType;
        $patientType = $request->patientType;
        $providerEmail2 = $request->providerEmail2;
        $verificationDetailsType = $request->verificationDetailsType;
        $employeeFirstName = $request->employeeFirstName;
        $employeeLastName = $request->employeeLastName;

        $erCardNumber = $request->erCardNumber;
        $patientFirstName = $request->patientFirstName;
        $patientLastName = $request->patientLastName;

        $now = Carbon::now();

        $cceId = $request->cceId != "null" ? Hashids::decode($request->cceId)[0] : null;

        $platform = $request->input('platform', null);

        $allowed_platform = ['viber', 'onsite-admum', 'onsite-petrn', 'onsite-spc', 'onsite-mitsu', 'onsite-pswri', 'mobile'];

        $allowed_platform_company = [
            'admum' => ['ADMUM', 'ADMUP', 'ADMUS', 'AMPC'],
            'petrn' => ['PETRN'],
            'spc' => ['SPC', 'SAACP', 'SAJMR', 'SSADI', 'SDMSC', 'SPSC'],
            'mitsu' => ['MITSU'],
            'pswri' => ['PSWRI', 'PSWRD'],
        ];

        $platform_company_name = [
            'admum' => 'Ateneo De Manila University',
            'petrn' => 'Petron Corporate',
            'spc' => 'Sumifru Corporation',
            'mitsu' => 'Mitsubishi Motors',
            'pswri' => 'Philippine Spring Water Resources'
        ];


        $isWeekday = $now->isWeekday() ? 1 : 0;

       if($verificationDetailsType === 'insurance'){
            $findPatient = Masterlist::where('member_id', strtoupper($erCardNumber))
                                        ->where('birth_date', $dob)
                                        ->first();
        }else{
            $findPatient = Masterlist::where('last_name', strtoupper($patientLastName))
                                    ->where('first_name', strtoupper($patientFirstName))
                                    ->where('birth_date', $dob)
                                    ->first();
        }

        $errorData = [
            'dependent_dob' => $patientType == "dependent" ? $dob : null,
            'dependent_first_name' => $patientType == "dependent" ? $patientFirstName : null,
            'dependent_last_name' => $patientType == "dependent" ? $patientLastName : null,
            'dependent_member_id' => $patientType == "dependent" ? $erCardNumber : null,
            'dob' => $patientType == "employee" ? $dob : null,
            'first_name' => $patientType == "employee" ? $patientFirstName : strtoupper($employeeFirstName),
            'is_dependent' => $patientType == "dependent" ? 1 : null,
            'last_name' => $patientType == "employee" ? $patientLastName : strtoupper($employeeLastName),
            'member_id' => $patientType == 'employee' ? $erCardNumber : null,
            'request_type' => 1
        ];

        // Check if the param platform is allowed
        if(isset($platform)){
            if(!in_array($platform, $allowed_platform)){

                $platform = [
                    'platform_value' => $platform
                ];

                $errorData = array_merge($errorData, $platform);

                ClientErrorLogs::create($errorData);
                return response()->json([
                    'message' => "Invalid platform"
                ], 404);
            }

            if(!in_array($platform, ['viber', 'mobile'])){
                $company_code = explode('-', $platform)[1];

                if(!in_array($findPatient->company_code, $allowed_platform_company[$company_code])){

                    $company_name = $platform_company_name[$company_code];
                    return response()->json([
                        'message' => "LOA issuance for this system is limited to $company_name members"
                    ], 404);
                }


            }
        }


        // Validate if we find the patient
        if(!$findPatient){

            $error_data = ClientErrorLogs::create($errorData);

            return response()->json([
                'message' => "Cannot find the patient",
                'error_data' => $error_data
            ], 404);
        }

        // Validate if the patient is dependent but it doesn't select "Patient is Dependent"
        if($findPatient->relation != "EMPLOYEE" && $patientType != "dependent"){
            return response()->json([
                'message' => "Selected patient is an dependent."
            ], 404);
        }

        if($findPatient->relation == "EMPLOYEE" && $patientType == "dependent"){
            return response()->json([
                'message' => "Selected patient is an employee."
            ], 404);
        }

        $today = Carbon::today();
        $incepto = Carbon::parse($findPatient->incepto)->startOfDay();

        if ($today->greaterThan($incepto)) {
            return response()->json([
                'message' => 'Your policy has already expired',
            ], 404);
        }

        $compcode = CompanyV2::where('corporate_compcode', $findPatient->company_code)
                            ->orWhere('prefix_compcode', $findPatient->company_code)
                            ->first();

        if($compcode && $compcode->isLaboratoryonhold){
            return response()->json([
                'message' => 'Temporarily onhold, please consult with your HR.'
            ], 404);
        }

        if($compcode){
            if($compcode->isSuspend){
                return response()->json([
                    'message' => "Your account is currently on hold, access to Client Care Portal is temporarily unavailable."
                ], 404);
            }
        }

        $isWeekdayCompany = CompanyV2::where('corporate_compcode', $findPatient->company_code)
            ->where('isWeekday', 1)
            ->exists();

        if ($isWeekdayCompany && $isWeekday === 1) {
            return response()->json([
                'message' => "Please refer to your HR"
            ], 404);
        }

        if(isset($request->provider) && $request->provider != 'undefined'){
            $provider = explode('--', $request->provider);

            $hospital = explode('||', $provider[0]);
            $provider_id = $hospital[0];
            $provider_name = $hospital[1];

            $provider_exclusion = explode('++', $provider_name);
            $provider_name_exclusion = $provider_exclusion[0];

            $loa_status = "Pending Approval";

            // Find Hospcode in sync
            $hospcode = Hospital::where('id', $provider_id)
                                ->where('status', 1)
                                ->first();

            // Check hospital exclusion
            if(!empty($provider)){
                if (!is_null($hospcode->hosp_code)) {
                    $hospitalExclusion = CompanyComplaintExcluded::where('compcode', $findPatient->company_code)
                                        ->where('hospcode', $hospcode->hosp_code)
                                        ->first();

                $allowMMCException = (
                    $findPatient->member_id === "APHIX00153" &&
                    $hospcode->hosp_code === "MMC"
                );

                $abivaAllowedTMCClinicsOnly = (
                    $findPatient->company_code === "APHI" &&
                    $hospcode->hosp_code === "TMC" &&
                    $hospcode->classification === 2
                );

                // SUMIFRU PLAN 4 AND 5 DEPENDENTS ACCESS FOR HEALTHWAY AND SAINT LUKES GLOBAL ONLY
                // TAKE NOTE: THIS HOSPITAL EXCLUSION IS HARDCODE, IT IS NOT INDICATED IN HOSPITAL EXCLUSION TABLE BECAUSE IT IS FOR DEPENDENTS ONLY
                $saintLukesGlobalId = 306;
                $sumifruPlans = [4, 5];
                $sumifruSubgroups = ['SSADI', 'SPSC', 'SPC', 'SDMSC', 'SAJMR', 'SAACP'];
                $isSumifru = in_array($findPatient->company_code, $sumifruSubgroups);
                $isRestrictedHospital = (
                    $hospcode->hosp_code == 'HLTHWY' ||
                    $hospcode->id == $saintLukesGlobalId
                );
                $isDependent = $patientType == 'dependent';
                $isAllowedPlan = in_array($findPatient->plan, $sumifruPlans);
                $allowedSumifruDependents = (
                    $isSumifru &&
                    $isRestrictedHospital &&
                    $isDependent &&
                    $isAllowedPlan
                );
                if (
                    $isSumifru &&
                    $isRestrictedHospital &&
                    $isDependent &&
                    !$isAllowedPlan
                ) {
                    return response()->json([
                        'message' => "$provider_name_exclusion is excluded from your policy."
                    ], 403);
                }



                if (!$allowMMCException && !$abivaAllowedTMCClinicsOnly && !$allowedSumifruDependents) {

                    if(isset($hospitalExclusion->plan)) {
                        $plan = explode(',', $hospitalExclusion->plan);

                        $custom_company_code = ['PAGS'];

                        // Check if the plan of patient is included in hospital exclusion
                        // Also, check if the companies hospital exclusion is specific by targeting the specific hospital ID

                        if (
                            (in_array($findPatient->plan, $plan) && isset($findPatient->plan) && !in_array($findPatient->company_code, $custom_company_code))
                            ||($findPatient->company_code == 'PAGS' && $provider_id == 39)
                        ) {
                            return response()->json([
                                'message' => "$provider_name_exclusion is excluded from your policy."
                            ], 404);
                        }

                    } elseif(!empty($hospitalExclusion)) {

                        if($findPatient->company_code == "PETRN"){
                            return response()->json([
                                'message' => "$provider_name_exclusion is excluded from your policy. Kindly refer to your onsite officer if you have additional inquiries"
                            ], 404);
                        }

                        return response()->json([
                            'message' => "$provider_name_exclusion is excluded from your policy."
                        ], 404);
                    }
                }


                }
            }else{
                return response()->json([
                    'message' => "Provider is inactive"
                ], 404);
            }



        }else{

            return response()->json([
                'message' => "Hospital Error"
            ], 404);

        }

        $isHrCompany = CompanyV2::where('corporate_compcode', $findPatient->company_code)
            ->where('isHR', 1)
            ->exists();

        // Dynamic HR notification recipients based on company code
        $hrUsers = HrUsers::where('comp_code', $findPatient->company_code)->get();
        $hrEmails = $hrUsers->pluck('email')->filter()->values()->toArray();
        $hrContacts = $hrUsers->pluck('contact_number')->filter()->values()->toArray();

        $clientData = [
            'request_type' => 1,
            'reference_number' => strtotime('now'),
            'email' => $email,
            'alt_email' => $alt_email,
            'contact' => $contact,
            'company_code' => $findPatient->company_code,
            'member_id' => $patientType == 'employee' ? $findPatient->member_id : null,
            'first_name' => $patientType == "employee" ? $findPatient->first_name : strtoupper($employeeFirstName),
            'last_name' => $patientType == "employee" ? $findPatient->last_name : strtoupper($employeeLastName),
            'dob' => $patientType == "employee" ? $dob : null,
            'is_dependent' => $patientType == "dependent" ? 1 : null,
            'dependent_member_id' => $patientType == "dependent" ? $findPatient->member_id : null,
            'dependent_first_name' => $patientType == "dependent" ? $findPatient->first_name : null,
            'dependent_last_name' => $patientType == "dependent" ? $findPatient->last_name : null,
            'dependent_dob' => $patientType == "dependent" ? $dob : null,
            'status' => $isHrCompany ? 12 : 2,
            'platform' => $isHrCompany ? 'hr' : ($cceId ? 'cce-request' : ($platform ? $platform : null)),
            'provider_email2' => $providerEmail2
        ];

        $client = Client::create($clientData);

        $clientRequestData = [
            'client_id' => $client->id,
            'member_id' => $findPatient->member_id,
            'provider_id' => $provider_id,
            'provider' => $provider_name,
            'loa_type' => $loaType,
            'loa_status' => $loa_status,
            'user_id_request' => $cceId,
        ];

        $callback = [
            'client_id' => $client->id,
            'failed_count' => 0
        ];

        ClientRequest::create($clientRequestData);
        Callback::create($callback);

        if($request->hasFile('files')){
            foreach($request->file('files') as $file){
                $path = $file->storeAs('Self-service/LAB/' . $client->reference_number, $file->getClientOriginalName(), 'llibiapp');
                $name = $file->getClientOriginalName();

                Attachment::create([
                    'request_id' => $client->id,
                    'file_name' => $name,
                    'file_link' => config('app.DO_ENDPOINT') . "/" . $path
                ]);
            }
        }

        $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                    : $client->first_name . ' ' . $client->last_name;
        $time = "30 - 45";

        $this->SendEmail($patientName, $time, $client->reference_number, $client->email);

        if($client->alt_email){
            $this->SendEmail($patientName, $time, $client->reference_number, $client->alt_email);
        }

        if($client->contact){
            $sms =
            "From Lacson & Lacson:\n\nHi $patientName,\n\nYou have successfully submitted your request for LOA.\n\nOur Client Care will respond to your request within $time minutes.\n\nYour reference number is $client->reference_number\n\nThis is an auto-generated SMS. Doesn’t support replies and calls.";
            $this->SendSMS($client->contact, $sms);
        }

        if ($isHrCompany) {
            $patient_name = $findPatient->last_name . ", " . $findPatient->first_name;
            $employee_name = $employeeLastName . ", " . $employeeFirstName;

            $bodyHR = array(
                'body' => view('send-hr-notification-request', [
                    'name' => $patient_name
                ]),
            );
            $sendHrEmail = false;

            foreach ($hrEmails as $hrEmail) {
                $sent = (new NotificationController)->EncryptedPDFMailNotification($employee_name, $hrEmail, $bodyHR);
                if ($sent) {
                    $sendHrEmail = true;
                }
            }

            // if ($findPatient->company_code === 'KOOLR') {
            //     (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'hrd@koolerindustries.com', $bodyHR);
            // }

            if($findPatient->corporate_compcode === 'HCHNI') {
                (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'grace.guevarra@halcyonmarine.com.ph', $bodyHR);
            }

            if ($findPatient->company_code === 'TEST') {
                (new NotificationController)->EncryptedPDFMailNotification($employee_name, 'loaapproval@yopmail.com', $bodyHR);
            }

            if ($sendHrEmail) {
                $smsMessage = "From Lacson & Lacson:\n\nHi HR,\n\nMember " . ucwords(strtolower($patient_name)) . " is requesting LOA. Kindly proceed to the LLIBI HR Portal for approval.";

                foreach ($hrContacts as $contactNum) {
                    $this->SendSMS($contactNum, $smsMessage);
                }
            }
        }

        return response()->json([
            'refno' => $client->reference_number
        ], 201);

    }

    public function validateReimbursement(Request $request)
    {
        $contact = $request->contact;

        $dob = $request->dob;
        $email = $request->email;
        $patientType = $request->patientType;
        $employeeFirstName = $request->employeeFirstName;
        $employeeLastName = $request->employeeLastName;

        $erCardNumber = $request->erCardNumber;
        $patientFirstName = $request->patientFirstName;
        $patientLastName = $request->patientLastName;

        $now = Carbon::now();

        $findPatient = Masterlist::where('last_name', strtoupper($patientLastName))
            ->where('first_name', strtoupper($patientFirstName))
            ->where('birth_date', $dob)
            ->first();

        if (!$findPatient) {
            $findPatientByERCard = Masterlist::where('member_id', $erCardNumber)
                ->where('birth_date', $dob)
                ->first();

            if (!$findPatientByERCard) {

                $errorData = [
                    'dependent_dob' => $patientType == "dependent" ? $dob : null,
                    'dependent_first_name' => $patientType == "dependent" ? $patientFirstName : null,
                    'dependent_last_name' => $patientType == "dependent" ? $patientLastName : null,
                    'dependent_member_id' => $patientType == "dependent" ? $erCardNumber : null,
                    'dob' => $patientType == "employee" ? $dob : null,
                    'first_name' => $patientType == "employee" ? $patientFirstName : strtoupper($employeeFirstName),
                    'is_dependent' => $patientType == "dependent" ? 1 : null,
                    'last_name' => $patientType == "employee" ? $patientLastName : strtoupper($employeeLastName),
                    'member_id' => $patientType == 'employee' ? $erCardNumber : null,
                    'request_type' => 1
                ];

                $error_data = ClientErrorLogs::create($errorData);

                return response()->json([
                    'message' => "Cannot find the patient",
                    'error_data' => $error_data
                ], 404);
            }

            // Get employee full name
            if ($patientType == "employee" && $findPatientByERCard->relation == "EMPLOYEE") {
                $employee_full_name = $findPatientByERCard->first_name . ' ' . $findPatientByERCard->last_name;
                $patient_full_name = $findPatientByERCard->first_name . ' ' . $findPatientByERCard->last_name;
            } else {
                //Must get the employee full name
                $dependent = Masterlist::where('empcode', $findPatientByERCard->empcode)
                    ->where('relation', 'EMPLOYEE')
                    ->first();

                if (!$dependent) {
                    return response()->json([
                        'message' => "Cannot find the employee record for this dependent"
                    ], 404);
                }

                $employee_full_name = $dependent->first_name . ' ' . $dependent->last_name;

                $patient_full_name = $findPatientByERCard->first_name . ' ' . $findPatientByERCard->last_name;
            }


            // Validate if the patient is dependent but it doesn't select "Patient is Dependent"
            if ($findPatientByERCard->relation != "EMPLOYEE" && $patientType != "dependent") {
                return response()->json([
                    'message' => "Selected patient is an dependent."
                ], 404);
            }

            if ($findPatientByERCard->relation == "EMPLOYEE" && $patientType == "dependent") {
                return response()->json([
                    'message' => "Selected patient is an employee."
                ], 404);
            }

            if ($now->greaterThan($findPatientByERCard->incepto)) {
                return response()->json([
                    'message' => "Your policy has already expired"
                ], 404);
            }

            return response()->json([
                'status' => 'Success',
                'member_id' => $findPatientByERCard->member_id,
                'patient_full_name' => $patient_full_name,
                'employee_full_name' => $employee_full_name,
                'company_name' => $findPatientByERCard->company_name
            ], 201);
        }

        // Validate if the patient is dependent but it doesn't select "Patient is Dependent"
        if ($findPatient->relation != "EMPLOYEE" && $patientType != "dependent") {
            return response()->json([
                'message' => "Selected patient is an dependent."
            ], 404);
        }

        if ($findPatient->relation == "EMPLOYEE" && $patientType == "dependent") {
            return response()->json([
                'message' => "Selected patient is an employee."
            ], 404);
        }

        if ($now->greaterThan($findPatient->incepto)) {
            return response()->json([
                'message' => "Your policy has already expired"
            ], 404);
        }

        // Get employee full name
        if ($patientType == "employee") {
            $employee_full_name = $findPatient->first_name . ' ' . $findPatient->last_name;
            $patient_full_name = $findPatient->first_name . ' ' . $findPatient->last_name;
        } else if ($patientType == "dependent") {
            //Must get the employee full name
            $dependent = Masterlist::where('empcode', $findPatient->empcode)
                ->where('relation', 'EMPLOYEE')
                ->first();

            if (!$dependent) {
                return response()->json([
                    'message' => "Cannot find the employee record for this dependent"
                ], 404);
            }

            $employee_full_name = $dependent->first_name . ' ' . $dependent->last_name;

            $patient_full_name = $findPatient->first_name . ' ' . $findPatient->last_name;
        }


        return response()
            ->json([
                'status' => 'Success',
                'member_id' => $findPatient->member_id,
                'patient_full_name' => $patient_full_name,
                'employee_full_name' => $employee_full_name,
                'company_name' => $findPatient->company_name
            ], 201);
    }

    public function CheckComplaint($complaintArr, $client){
        $complaint = [];
        $isComplaintApproved = false;

        if (isset($complaintArr)) {

        foreach ($complaintArr as $key => $value) {



            $nValue = strtoupper($value['label']);

            //$this->CheckComplaint($value['label']);

            $check = Complaint::where('title', 'like', $nValue)

            ->get();

            if (count($check) == 0) {

            Complaint::create(['title' => $nValue]);

            } else{
                $isComplaintApproved = true;
            }

            $complaint[] = $nValue;

        }

        $complaint = implode(', ', $complaint);

        }
        $client->update([
            'is_complaint_has_approved' => $isComplaintApproved
        ]);
        return $complaint;

    }

    private function SendEmail($patientName, $time, $ref_no, $email){
        $body = view('send-request-loa-notification-patient', [
            'name' => $patientName,
            'within' => $time,
            'ref' => $ref_no
        ]);
        $emailer = new SendingEmail(email: $email, body: $body, subject: 'CLIENT CARE PORTAL - ACCOUNT NOTIFICATION');
        $emailer->send();
        return true;
    }

    private function SendFollowUpRequestEmail($email, $client)
    {
        $patientName = $client->is_dependent == 1 ? $client->dependent_first_name . " " . $client->dependent_last_name
                    : $client->first_name . ' ' . $client->last_name;

        $body = view('send-follow-up-request-notification', [
            'patientName' => $patientName
        ])->render();

        $emailer = new SendingEmail(email: $email, body: $body, subject: 'Follow-up Request Notification');
        $emailer->send();
        return response()->json([
            'message' => 'Email sent successfully'
        ], 200);
    }

    private function SendSMS($sms, $message){
        $ch = curl_init('http://46.250.238.187/goip/sendsms/');

        $parameters = array(
            'auth' => array('username' => "root", 'password' => "LACSONSMS"), //Your API KEY
            'provider' => "SIMNETWORK2",
            'number' => $sms,
            'content' => $message,
          );
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        //Send the parameters set above with the request
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($parameters));

        // Receive response from server
        $output = curl_exec($ch);
        curl_close($ch);
    }


    public function searchComplaint(Request $request){

        $complaint = $request->complaint;

        $complaint_list = Complaint::where('title', 'like', "%$complaint%")
                                    ->where('is_status', 1)
                                    ->select(
                                        DB::raw('id + 20 as value'),
                                        'title as label'
                                    )
                                    ->get();

        return $complaint_list;
    }

    public function ExclusionComplaintCompany($compcode, $complaints){

        $isExcluded = false;

        $toothExclusion = ['TOOTHACHE', 'TOOTH EXTRACTION'];

        if(isset($complaints)){
            foreach($complaints as $complaint){

                $label = strtoupper($complaint['label']);
                $labelWords = explode(' ', strtoupper($label));

                if(in_array($label, $toothExclusion)){
                    $isExcluded = true;

                    return $isExcluded;
                }


                $findExclusion = CompanyComplaintExcluded::where('compcode', $compcode)
                                                        ->whereIn('complaint', $labelWords)
                                                        ->first();

                if($findExclusion){
                    $isExcluded = true;

                    return $isExcluded;
                }
            }
            return $isExcluded;
        }
    }

    public function submitFollowUpRequest(Request $request)
    {
        $client = Client::where('reference_number', $request->reference_number)->first();

        if (!$client) {
            return response()->json([
                'message' => 'Member not found'
            ], 404);
        }

        if ($client->status == 3) {
            return response()->json([
                'message' => 'Your request was already approved.',
                'type' => 'thumbsup'
            ], 200);
        }

        if ($client->status == 4) {
            return response()->json([
                'message' => 'Sorry, your request was disapproved. Kindly check your email.',
                'type' => 'warning'
            ], 200);
        }

        if ($client->status != 2) {
            return response()->json([
                'message' => 'You cannot submit a follow-up request for this transaction.',
                'type' => 'warning'
            ], 200);
        }

        if ($client->follow_up_request_quantity >= 5) {
            return response()->json([
                'message' => 'You have reached the maximum limit for submitting a follow up request.',
                'limit_reached' => true
            ], 403);
        }

        $checkRestriction = ClientFollowUpRequest::where('member_id', $client->member_id)
            ->where('reference_number', $client->reference_number)
            ->where('created_at', '>=', Carbon::now()->subMinutes(5))
            ->first();

        if ($checkRestriction) {
            return response()->json([
                'message' => 'Please wait for 5 minutes before making another follow up.'
            ], 429);
        }

        if (is_null($client->follow_up_request_quantity)) {
            $client->follow_up_request_quantity = 1;
        } else {
            $client->follow_up_request_quantity += 1;
        }

        $client->save();

        ClientFollowUpRequest::create([
            'member_id' => $client->member_id,
            'reference_number' => $client->reference_number,
        ]);

        if ($client->follow_up_request_quantity === 5) {
            $email = "rosemerino@llibi.com";
            $this->SendFollowUpRequestEmail($email, $client);
        }

        return response()->json([
            'message' => 'Follow up request submitted successfully',
            'follow_up_request_quantity' => $client->follow_up_request_quantity
        ], 200);
    }

}
