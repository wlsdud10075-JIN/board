<?php

// 사용자 관리 화면(/users · 관리 role + super).

return [
    'title' => '사용자 관리',
    'subtitle' => '계정 생성·역할·활성여부를 관리합니다. 비활성 계정은 업무화면 접근이 차단됩니다. 시스템관리자 지정과 시스템관리자 계정 수정은 시스템관리자만 가능합니다.',
    'add_user' => '사용자 추가',
    'edit_user' => '사용자 수정',

    // 테이블 헤더
    'col_name' => '이름',
    'col_email' => '이메일',
    'col_perm_role' => '권한 / 역할',
    'col_car_erp_match' => 'car-erp 영업 매칭',
    'col_status' => '상태',

    // 행
    'me' => '나',
    'status_active' => '활성',
    'status_inactive' => '비활성',
    'action_deactivate' => '비활성화',
    'action_activate' => '활성화',
    'super_row_locked' => '상위 등급 전용',

    // 폼
    'label_name' => '이름',
    'ph_name' => '홍길동',
    'label_email' => '이메일 (로그인 ID)',
    'ph_email' => 'user@board.test',
    'label_phone' => '휴대폰 (알림톡 수신)',
    'ph_phone' => '010-1234-5678',
    'label_region' => '담당 지역',
    'region_hint' => '이 지역 차량이 검차 화면에 자동으로 배정되고, 지역 검차 알림톡도 여기로 갑니다',
    'ph_region' => '예: 경기 화성시',
    'label_role' => '역할',
    'label_car_erp_email' => 'car-erp 영업 이메일',
    'optional_only_if_different' => '(선택 · 로그인과 다를 때만)',
    'ph_car_erp_email' => 'car-erp 영업담당자 이메일',
    'hint_car_erp_email' => '연동 B는 <b>이메일로 car-erp 영업담당자를 자동 매칭</b>합니다. <b>위 로그인 이메일 = car-erp 영업 이메일이면 비워두세요</b>(자동 매칭). 로그인 이메일이 다를 때만 여기에 car-erp 영업 이메일을 적으면 그걸로 매칭합니다.',
    'label_respond_email' => 'respond.io 상담원 이메일',
    'ph_respond_email' => 'respond.io 상담원 이메일',
    'hint_respond_email' => '연동 A <b>승격 대기</b>는 respond.io 대화 담당 상담원에게만 보입니다. <b>로그인 이메일 = respond.io 상담원 이메일이면 비워두세요</b>(자동 매칭). 다를 때만 여기에 적으면 그걸로 라우팅합니다.',
    'label_password' => '비밀번호',
    'label_password_edit_suffix' => '(변경 시에만 입력)',
    'ph_password_keep' => '비워두면 기존 유지',
    'ph_password_new' => '6자 이상',
    'active_checkbox' => '활성 계정 (로그인 허용)',

    // flash / 검증 메시지
    'saved' => '저장되었습니다.',
    'err_cannot_deactivate_self' => '본인 계정은 비활성화할 수 없습니다.',
    'err_cannot_remove_own_super' => '본인의 시스템관리자 권한은 해제할 수 없습니다.',
    'err_super_target_forbidden' => '상위 등급(시스템관리자·업무관리자) 계정은 같은 등급 이상만 수정할 수 있습니다.',
    'search_ph' => '이름 · 이메일 · 전화번호',
    'filter_all' => '전체',
    'per_page' => ':count명씩',
    'filter_perm_super' => '시스템관리자',
    'label_tier' => '등급',
    'tier' => ['user' => '일반', 'manager' => '업무관리자', 'admin' => '최고관리자', 'super' => '시스템관리자'],
    'tier_desc' => [
        'user' => '역할(영업·현지확인·경매·관리)대로 화면을 씁니다. 업무일지를 작성합니다.',
        'manager' => '역할 무관 전체 화면 + 감사 로그 + 사용자관리(위 등급 제외). 등급 지정·기능설정은 못 합니다. 팀장으로 지정하면 업무일지 1차 결재.',
        'admin' => '업무관리자 권한 + 등급 지정(시스템관리자 제외). 기능설정·포털 대신 실행은 못 합니다. 결재 직급(부장·상무·대표)을 줍니다.',
        'super' => '전체 + 기능설정 + 포털 대신 실행.',
    ],
    'label_approval_title' => '결재 직급 (업무일지)',
    'title_none' => '없음',
    'team_leader_option' => '팀장으로 지정',
    'title_hint' => '직급마다 1명입니다 — 지정하면 같은 직급의 기존 사람은 해제됩니다.',
    'title_badge' => '결재 :title',
    'title_released' => '(:title 직급이 :names 님에게서 옮겨졌습니다)',
    'err_cannot_grant_tier' => '그 등급은 줄 수 없습니다.',
    'filter_perm_admin' => '최고관리자',
    'filter_perm_manager' => '업무관리자',
    'filter_perm_user' => '일반',
    'count' => ':count명',
    'search_empty' => '조건에 맞는 사용자가 없습니다.',
    // 👁️ 뷰어(읽기 전용) 계정(2026-12-03)
    'viewer_label' => '뷰어 (읽기 전용)',
    'viewer_short' => '뷰어',
    'viewer_note' => '최고관리자와 같은 메뉴를 보지만 저장 · 삭제 · 발송 · 결재 · 엑셀 내려받기를 할 수 없습니다. 알림톡 · 휴대폰 알림을 받지 않고 결재선에도 들어가지 않습니다.',
];
